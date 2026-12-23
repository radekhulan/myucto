<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\DimensionAction;
use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Bulk\BulkContext;
use MyInvoice\Service\Accounting\Bulk\SetDimensionsOperation;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\DocumentJournalSync;
use MyInvoice\Service\Accounting\DocumentRepostService;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService;
use MyInvoice\Service\Accounting\PostingService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Dimenze stornovaného dokladu se promítnou do jeho zápisu i protizápisu.
 *
 * Stornovaný doklad nemá živý zápis; uložení dimenzí (panel Dimenze, hromadná akce)
 * dřív změnilo jen hlavičku dokladu a deník se s dokladem rozešel. Teď se stornovaný
 * pár přerazítkuje stejnými pravidly jako živý zápis, a co jde provést jen přeúčtováním
 * nebo narazí na zámek kteréhokoli zápisu páru, se odmítne celé (doklad se nezmění).
 * Vše v jedné transakci, tearDown rollbackne.
 */
#[Group('integration')]
final class DimensionCancelledDocumentTest extends TestCase
{
    private const YEAR = 2094;

    private const SOURCE = ['invoice' => 'invoice', 'purchase_invoice' => 'purchase_invoice', 'cash_document' => 'cash', 'other_item' => 'other_item'];
    private const CANCELLED = [
        'invoice' => ['invoices', 'cancelled'],
        'purchase_invoice' => ['purchase_invoices', 'cancelled'],
        'cash_document' => ['cash_documents', 'reversed'],
        'other_item' => ['other_items', 'reversed'],
    ];
    /** typ dokladu => [rozvahový účet, výsledkový účet, strana výsledkového] */
    private const ACCOUNTS = [
        'invoice' => ['311', '602', 'credit'],
        'purchase_invoice' => ['321', '518', 'debit'],
        'cash_document' => ['211', '501', 'debit'],
        'other_item' => ['321', '518', 'debit'],
    ];

    private Connection $db;
    private PostingService $posting;
    private DimensionService $dimensions;
    private DimensionAssignmentRepository $assignments;
    private AccountingPeriodRepository $periods;
    private DocumentJournalSync $sync;
    private DimensionAction $action;
    private JournalPairCorrectionService $pairs;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private int $czId = 0;
    private int $clientId = 0;
    private int $previousPeriodId = 0;
    private int $periodId = 0;
    private int $projectType = 0;
    private int $centerType = 0;
    private bool $inTx = false;
    private bool $committed = false;
    private ?Connection $other = null;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->posting = $container->get(PostingService::class);
            $this->dimensions = $container->get(DimensionService::class);
            $this->assignments = $container->get(DimensionAssignmentRepository::class);
            $this->periods = $container->get(AccountingPeriodRepository::class);
            $this->sync = $container->get(DocumentJournalSync::class);
            $this->action = $container->get(DimensionAction::class);
            $this->pairs = $container->get(JournalPairCorrectionService::class);
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->currencyId === 0 || $this->vatRateId === 0 || $this->userId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data (currency/vat_rate/user/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $this->supplierId = $this->supplier('Stornované dimenze s.r.o.');
        $seeder->seedForSupplier($this->supplierId);
        $this->previousPeriodId = $this->periods->create($this->supplierId, self::YEAR - 1, (self::YEAR - 1) . '-01-01', (self::YEAR - 1) . '-12-31');
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $this->clientId = $this->client();
        $this->dimensions->setEnabled($this->supplierId, true);
        $types = $this->dimensions->ensureDefaultTypes($this->supplierId, ['projekt', 'stredisko']);
        $this->projectType = $types['project'];
        $this->centerType = $types['cost_center'];
    }

    protected function tearDown(): void
    {
        if ($this->other !== null) {
            if ($this->other->pdo()->inTransaction()) {
                $this->other->pdo()->rollBack();
            }
            $this->other->close();
        }
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($this->committed) {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout=50');
                foreach (['activity_log', 'journal_entries', 'document_dimensions', 'document_dimension_splits', 'invoices', 'clients'] as $table) {
                    $pdo->prepare('DELETE FROM ' . $table . ' WHERE supplier_id = ?')->execute([$this->supplierId]);
                }
                \MyInvoice\Tests\Support\SupplierCascadeCleanup::delete($pdo, $this->supplierId);
            }
            $this->db->close();
        }
    }

    /** @return array<string,array{0:string}> */
    public static function documents(): array
    {
        return [
            'vydaná faktura' => ['invoice'],
            'přijatá faktura' => ['purchase_invoice'],
            'pokladní doklad' => ['cash_document'],
            'ostatní položka' => ['other_item'],
        ];
    }

    #[DataProvider('documents')]
    public function testCancelledDocumentDimensionsReachEntryAndReversal(string $docType): void
    {
        $center = $this->value($this->centerType, 'STORNO-C');
        [$docId, $entryId, $reversalId] = $this->cancelled($docType, self::YEAR . '-03-10');

        $saved = $this->dimensions->saveDocument($this->supplierId, $docType, $docId, [$this->centerType => $center], null);

        self::assertSame([$this->centerType => $center], $saved['header']);
        self::assertGreaterThan(0, $saved['restamp']['lines']);
        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null, 'Dimenze dokladu se promítla do stornovaného zápisu.');
        self::assertSame($this->lines($entryId), $this->lines($reversalId), 'Protizápis nese tytéž dimenze, rozpady i původ jako zápis.');
    }

    public function testHeaderSplitReachesBothEntriesOfPair(): void
    {
        $a = $this->value($this->centerType, 'SPLIT-A');
        $b = $this->value($this->centerType, 'SPLIT-B');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], null, false,
            [0 => [$this->centerType => [['value_id' => $a, 'share' => 0.6], ['value_id' => $b, 'share' => 0.4]]]]);

        self::assertNotSame([], $this->resultLine($entryId)['splits'], 'Výnosový řádek nese rozpad hlavičky.');
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    public function testRemovedHeaderDimensionLeavesBothEntries(): void
    {
        $center = $this->value($this->centerType, 'GONE');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        self::assertSame($center, $this->resultLine($reversalId)['dimensions'][$this->centerType] ?? null);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], null);

        self::assertSame([], $this->resultLine($entryId)['dimensions']);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    /** @return array<string,array{0:bool}> */
    public static function liveOrCancelled(): array
    {
        return ['živý doklad' => [false], 'stornovaný doklad' => [true]];
    }

    #[DataProvider('liveOrCancelled')]
    public function testRemovedItemDimensionLeavesLinesLikeLiveDocument(bool $cancelled): void
    {
        $center = $this->value($this->centerType, 'ITEM-GONE');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $cancelled ? $this->cancel('invoice', $docId, $entryId) : null;
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->centerType => $center]]);
        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], []);

        self::assertSame([], $this->resultLine($entryId)['dimensions'], 'Odebraná dimenze položky zmizí z řádku.');
        if ($reversalId !== null) {
            self::assertSame($this->lines($entryId), $this->lines($reversalId));
        }
    }

    /**
     * Dvojice přeúčtovaná opravným zápisem (před stornem dokladu): storno celého zápisu ji
     * nezrcadlí podruhé (`journal_pair_reversals`), protizápis má o její řádky méně a pár se
     * páruje bez ní. Změna dimenzí dokladu se promítne do řádků dvojice na originálu i do
     * opravného zápisu (zrcadlo i nová dvojice), takže se obrat každého účtu po dimenzi
     * vynuluje stejně jako bez dimenze, u živého i stornovaného dokladu.
     */
    #[DataProvider('liveOrCancelled')]
    public function testPairRepostedBeforeCancelIsLeftOutOfMirror(bool $cancelled): void
    {
        $center = $this->value($this->centerType, 'PAIR-R');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $reversalId = $cancelled ? $this->cancel('invoice', $docId, $entryId, self::YEAR . '-04-05') : null;
        if ($reversalId !== null) {
            self::assertCount(2, $this->lineIds($reversalId), 'Storno zápisu nezrcadlí přeúčtovanou dvojici.');
        }

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        $original = $this->lines($entryId);
        self::assertSame([$this->centerType => $center], $original[1]['dimensions']);
        self::assertSame([$this->centerType => $center], $original[3]['dimensions'], 'Řádek přeúčtované dvojice se mění jako u živého zápisu.');
        foreach ($this->lines($correctionId) as $no => $line) {
            self::assertSame([$this->centerType => $center], $line['dimensions'], 'Řádek ' . $no . ' opravného zápisu nese dimenzi dokladu.');
        }
        if ($reversalId !== null) {
            self::assertSame(array_slice($original, 0, 2), $this->lines($reversalId), 'Protizápis zrcadlí jen dvojici, kterou stornoval.');
        }
        // Storno dokladu stornuje i novou dvojici opravného zápisu (vlastním zápisem).
        $chain = [$entryId, $correctionId, ...$this->correctionsOf($correctionId), ...($reversalId ? [$reversalId] : [])];
        self::assertCount($cancelled ? 4 : 2, $chain);
        self::assertSame(['311' => 0.0, '602' => 0.0, '604' => 0.0, '343.100' => 0.0], $this->turnoverWithout($center, $chain, ['311', '602', '604', '343.100']),
            'Obrat bez střediska je po promítnutí nulový: žádný řádek žádného zápisu nezůstal se starou hodnotou.');
        self::assertSame(0.0, $this->turnoverOf('604', $center, $chain), 'Přeúčtovaná dvojice se po středisku vynuluje, výnos nese nová dvojice.');
        foreach (['311' => 1000.0, '602' => -500.0, '343.100' => -500.0] as $account => $live) {
            self::assertSame($cancelled ? 0.0 : $live, $this->turnoverOf((string) $account, $center, $chain), 'Obrat účtu ' . $account . ' po středisku.');
        }
    }

    /**
     * Opravný zápis dvojice v uzavřeném období, ručně upravený (jiná částka) nebo stornovaný celý.
     * Uzavřené období a neshoda: uložení se odmítne celé s čísly obou zápisů. Storno opravného
     * zápisu: dimenze dostane i jeho protizápis, aby se opravný zápis vynuloval.
     *
     * @return array<string,array{0:string}>
     */
    public static function correctionCases(): array
    {
        return ['uzavřené období' => ['closed'], 'upravený opravný zápis' => ['edited'], 'stornovaný opravný zápis' => ['reversed']];
    }

    #[DataProvider('correctionCases')]
    public function testPairCorrectionLockedEditedOrReversed(string $case): void
    {
        $center = $this->value($this->centerType, 'CORR-' . $case);
        [$docId, $entryId, $correctionId] = $this->repostedPair((self::YEAR - 1) . '-12-10', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        $before = [$this->lines($entryId), $this->lines($correctionId)];
        if ($case === 'closed') {
            $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        } elseif ($case === 'edited') {
            $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 400 WHERE entry_id = ? AND pair_no = 1')->execute([$correctionId]);
        } else {
            $correctionReversal = $this->reverse($correctionId);
        }

        if ($case === 'reversed') {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
            self::assertSame($this->lines($correctionId), $this->lines($correctionReversal), 'Protizápis opravného zápisu ho zrcadlí i s dimenzí.');
            self::assertSame([$this->centerType => $center], $this->lines($correctionId)[0]['dimensions']);
            return;
        }
        $e = $this->refused($case === 'closed' ? 'period_not_open' : 'pair_correction_mismatch',
            fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertSame(409, $e->httpStatus);
        self::assertStringEndsWith('#' . $entryId . ', #' . $correctionId, $e->getMessage());
        self::assertSame($before, [$this->lines($entryId), $this->lines($correctionId)]);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /**
     * Ruční úprava jiného typu na řádku opravného zápisu (O2) zůstane, změní se jen typ dokladu.
     */
    public function testManualTypeOnPairCorrectionIsKept(): void
    {
        $center = $this->value($this->centerType, 'CORR-O2');
        $project = $this->value($this->projectType, 'CORR-O2P');
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $line = $this->lineIds($correctionId)[3];
        $this->dimensions->saveEntryLines($this->supplierId, $correctionId, [$line => [$this->projectType => $project]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame([$this->centerType => $center, $this->projectType => $project], $this->resultLineById($line));
    }

    /**
     * Doklad nově určí hodnotu, kterou řádky páru už nesou (ruční volba v deníku): hodnota se
     * nemění, a tak ani její původ, na živém zápisu stejně jako na obou zápisech páru.
     */
    /** @return array<string,array{0:bool,1:bool}> */
    public static function originCases(): array
    {
        return [
            'živý, ruční původ' => [false, true], 'stornovaný, ruční původ' => [true, true],
            'živý, neznámý původ' => [false, false], 'stornovaný, neznámý původ' => [true, false],
        ];
    }

    #[DataProvider('originCases')]
    public function testSameValueFromDocumentKeepsOriginOnBothEntries(bool $cancelled, bool $explicit): void
    {
        $center = $this->value($this->centerType, 'ORIGIN');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $cancelled ? $this->cancel('invoice', $docId, $entryId) : null;
        foreach (array_filter([$entryId, $reversalId]) as $id) {
            if ($explicit) {
                $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[1] => [$this->centerType => $center]]);
            } else {
                $this->assignments->insertLineDimensions($this->supplierId, $this->lineIds($id)[1], [$this->centerType => $center]);
            }
        }
        self::assertSame($explicit ? 'explicit' : 'unknown', $this->resultLine($entryId)['origins'][$this->centerType]['origin'] ?? 'unknown');
        $before = array_map(fn (int $id): array => $this->resultLine($id), array_filter([$entryId, $reversalId]));

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($before, array_map(fn (int $id): array => $this->resultLine($id), array_filter([$entryId, $reversalId])),
            'Hodnota i její ruční původ na řádku zůstaly na každém zápisu.');
    }

    public function testManualDimensionOnReversalOnlyIsKept(): void
    {
        // O2: ruční úprava řádku protizápisu v deníku; doklad typ neurčuje, změna dokladu ji nepřepíše.
        $center = $this->value($this->centerType, 'MANUAL-C');
        $manual = $this->value($this->projectType, 'MANUAL-P');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->dimensions->saveEntryLines($this->supplierId, $reversalId, [$this->lineIds($reversalId)[1] => [$this->projectType => $manual]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame([$this->centerType => $center], $this->resultLine($entryId)['dimensions']);
        $expected = [$this->centerType => $center, $this->projectType => $manual];
        ksort($expected);
        self::assertSame($expected, $this->resultLine($reversalId)['dimensions'], 'Protizápis dostal změnu dokladu a ruční projekt zůstal.');
    }

    public function testPairWithEntryInClosedPeriodIsRefusedWholly(): void
    {
        $center = $this->value($this->centerType, 'CLOSED');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', (self::YEAR - 1) . '-12-20', self::YEAR . '-01-10');
        $this->periods->setStatus($this->previousPeriodId, $this->supplierId, 'closed');
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $this->refused('period_not_open', fn () => $this->dimensions->saveDocument(
            $this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertSame([], $this->header('invoice', $docId), 'Hlavička dokladu se nezměnila.');
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)], 'Zápis ani protizápis se nezměnil.');
    }

    public function testReversalInClosedPeriodIsRefusedWholly(): void
    {
        $center = $this->value($this->centerType, 'CLOSED-R');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', (self::YEAR - 1) . '-12-20', (self::YEAR - 1) . '-12-28');
        // Originál se přesune do otevřeného období, protizápis zůstane v uzavřeném.
        $this->db->pdo()->prepare('UPDATE journal_entries SET period_id = ?, entry_date = ? WHERE id = ?')
            ->execute([$this->periodId, self::YEAR . '-01-05', $entryId]);
        $this->periods->setStatus($this->previousPeriodId, $this->supplierId, 'closed');
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $e = $this->refused('period_not_open', fn () => $this->dimensions->saveDocument(
            $this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertStringEndsWith('Zápis: #' . $entryId . ', #' . $reversalId, $e->getMessage());
        self::assertSame([], $this->header('invoice', $docId));
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    public function testRedStornoOriginalIsMirroredByOppositeSign(): void
    {
        $center = $this->value($this->centerType, 'RED');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET is_red_storno = 1 WHERE entry_id = ?')->execute([$entryId]);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        self::assertSame(['0'], array_values(array_unique(array_map('strval', $this->column($reversalId, 'is_red_storno')))), 'Červené storno ruší kladný řádek.');
        self::assertSame($this->column($entryId, 'side'), $this->column($reversalId, 'side'), 'Červené storno ruší na stejné straně.');

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    public function testManuallyChangedReversalIsRefusedAndNamesEntry(): void
    {
        $center = $this->value($this->centerType, 'EDITED');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $e = $this->refused('cancelled_pair_mismatch', fn () => $this->dimensions->saveDocument(
            $this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertSame(409, $e->httpStatus);
        self::assertStringContainsString('#' . $reversalId, $e->getMessage());
        self::assertStringContainsString('#' . $entryId, $e->getMessage());
        self::assertStringContainsString('účetním deníku', $e->getMessage());
        self::assertStringEndsWith('#' . $entryId . ', #' . $reversalId, ErrorCatalog::lookup($e->getMessage(), 'en'));
        self::assertStringStartsWith('The reversing entry', ErrorCatalog::lookup($e->getMessage(), 'en'));
        self::assertSame([], $this->header('invoice', $docId));
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    public function testUnchangedSaveDoesNotTouchManuallyEditedReversal(): void
    {
        [$docId, , $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], null);

        self::assertSame(0, $saved['restamp']['lines'], 'Uložení beze změny páru nesahá na ručně upravené storno.');
    }

    public function testRepostedDocumentChangesOnlyLiveEntry(): void
    {
        $center = $this->value($this->centerType, 'LIVE');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $old = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $oldReversal = $this->reverse($old);
        $live = $this->postFor('invoice', $docId, self::YEAR . '-03-11');

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($live)['dimensions'][$this->centerType] ?? null);
        self::assertSame([], $this->resultLine($old)['dimensions'], 'Starý pár přeúčtovaného dokladu je historie.');
        self::assertSame([], $this->resultLine($oldReversal)['dimensions']);
    }

    public function testCancelledAfterRepostChangesOnlyLastPair(): void
    {
        $center = $this->value($this->centerType, 'LAST');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $old = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $oldReversal = $this->reverse($old);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-11');
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
        self::assertSame([], $this->resultLine($old)['dimensions']);
        self::assertSame([], $this->resultLine($oldReversal)['dimensions']);
    }

    public function testReversedButNotCancelledDocumentKeepsPair(): void
    {
        $center = $this->value($this->centerType, 'DRAFT');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $this->reverse($entryId);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame([], $this->resultLine($entryId)['dimensions'], 'Doklad, který není stornovaný, se zaúčtuje znovu; storno zůstává historií.');
        self::assertSame([], $this->resultLine($reversalId)['dimensions']);
    }

    /**
     * Faktura nejdřív odúčtovaná (zápis stornovaný bez nového) a teprve potom stornovaná: storno
     * dokladu už nový protizápis nevytvoří a doklad se znovu nezaúčtuje. Jeho poslední pár je pár
     * stornovaného dokladu a dimenze se do něj promítnou, jinak by se doklad a deník rozešly.
     */
    public function testDocumentUnpostedBeforeCancelUsesItsLastPair(): void
    {
        $center = $this->value($this->centerType, 'UNPOSTED');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $this->reverse($entryId);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$docId]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    public function testSplitAcrossItemsOnSingleLineIsRefusedForCancelledDocument(): void
    {
        $a = $this->value($this->centerType, 'ITEM-A');
        $b = $this->value($this->centerType, 'ITEM-B');
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $e = $this->refused('cancelled_document_repost', fn () => $this->dimensions->saveDocument(
            $this->supplierId, 'invoice', $docId, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]));

        self::assertStringContainsString('#' . $entryId, $e->getMessage());
        self::assertStringStartsWith('The document is cancelled', ErrorCatalog::lookup($e->getMessage(), 'en'));
        self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'invoice', $docId)['items']);
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    public function testLegacyLineTypeOfPairIsKeptAndDoesNotBlockSave(): void
    {
        // Převzatý řádek (převod z jiného programu) nese typ, který doklad vůbec nemá.
        $center = $this->value($this->centerType, 'NEW-C');
        $legacy = $this->value($this->projectType, 'LEGACY-P');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        foreach ([...$this->lineIds($entryId), ...$this->lineIds($reversalId)] as $lineId) {
            $this->assignments->replaceLineDimensions($this->supplierId, $lineId, [$this->projectType => $legacy]);
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        foreach ([$entryId, $reversalId] as $id) {
            foreach ($this->lines($id) as $line) {
                self::assertSame($legacy, $line['dimensions'][$this->projectType] ?? null, 'Převzatá dimenze řádku zůstala.');
            }
        }
        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    public function testPreviewShowsPairLinesAsSaved(): void
    {
        $center = $this->value($this->centerType, 'PREVIEW');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');

        $preview = $this->dimensions->previewDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertFalse($preview['refused']);
        self::assertSame([$entryId, $reversalId], array_values(array_unique(array_column($preview['lines'], 'entry_id'))));
        self::assertSame([], $this->resultLine($entryId)['dimensions'], 'Náhled nic neuložil.');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        $saved = [];
        foreach ([$entryId, $reversalId] as $id) {
            foreach ($this->assignments->entryLineDimensions($this->supplierId, $id) as $lineId => $dims) {
                ksort($dims);
                $saved[$lineId] = $dims;
            }
        }
        foreach ($preview['lines'] as $line) {
            $dims = $line['dimensions'];
            ksort($dims);
            self::assertSame($saved[$line['id']] ?? [], $dims, 'Náhled = výsledek uložení (řádek ' . $line['id'] . ').');
        }
    }

    public function testPreviewRefusesWhatSaveRefuses(): void
    {
        $center = $this->value($this->centerType, 'PREVIEW-X');
        [$docId, , $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);

        $this->refused('cancelled_pair_mismatch', fn () => $this->dimensions->previewDocument(
            $this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));
    }

    public function testBulkHeaderActionSkipsCancelledDocumentThatCannotChange(): void
    {
        $center = $this->value($this->centerType, 'BULK');
        [$ok, $okEntry, $okReversal] = $this->cancelled('invoice', self::YEAR . '-03-10');
        [$closed, $closedEntry] = $this->cancelled('invoice', (self::YEAR - 1) . '-12-20', self::YEAR . '-01-10');
        $live = $this->document('invoice', self::YEAR . '-03-12');
        $liveEntry = $this->postFor('invoice', $live, self::YEAR . '-03-12');
        $this->periods->setStatus($this->previousPeriodId, $this->supplierId, 'closed');

        $res = $this->bulk([$ok, $closed, $live], [$this->centerType => $center]);

        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing([$ok, $live], $res['body']['updated']);
        self::assertCount(1, $res['body']['skipped']);
        self::assertSame($closed, (int) $res['body']['skipped'][0]['id']);
        self::assertSame('period_not_open', $res['body']['skipped'][0]['code']);
        self::assertSame($center, $this->resultLine($okEntry)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($okEntry), $this->lines($okReversal));
        self::assertSame($center, $this->resultLine($liveEntry)['dimensions'][$this->centerType] ?? null);
        self::assertSame([], $this->resultLine($closedEntry)['dimensions']);
        self::assertSame([], $this->header('invoice', $closed));
    }

    public function testListBulkOperationCarriesDimensionsToPairAndRestoresThem(): void
    {
        $center = $this->value($this->centerType, 'LIST');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center]];

        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', true);
        self::assertSame([], $this->resultLine($entryId)['dimensions'], 'Běh nanečisto nic neuložil.');
        $lineRows = array_values(array_filter($dry['after'], static fn (array $r): bool => $r['kind'] === 'line'));
        self::assertCount(count($this->lineIds($entryId)) + count($this->lineIds($reversalId)), $lineRows, 'Snímek hromadné akce ukazuje řádky páru.');

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false, $dry['fingerprint_before']);

        self::assertSame($dry['fingerprint_after'], $applied['fingerprint_after']);
        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after']);
        self::assertSame([], $this->resultLine($entryId)['dimensions'], 'Vrácení hromadné akce vrátí i pár.');
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    /**
     * Hromadná akce nad stornovaným dokladem provedená před touto změnou: změnila jen hlavičku
     * a otisk nemá řádky páru. Vrácení ji přesto vrátí (ne changed_after_apply) a pár srovná
     * s vrácenou hlavičkou; změnu hlavičky od akce odhalí dál.
     */
    public function testRollbackOfActionAppliedBeforeDeployMatchesOldFingerprint(): void
    {
        $center = $this->value($this->centerType, 'OLD');
        $other = $this->value($this->centerType, 'OTHER');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $row = static fn (array $dims): array => ['kind' => 'header', 'no' => 0, 'line_id' => null, 'dimensions' => $dims, 'splits' => []];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->centerType => $center], []);
        $oldAfter = DimensionService::snapshotFingerprint([$row([$this->centerType => $center])]);

        $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, [$row([])], $oldAfter);

        self::assertTrue($restored['changed']);
        self::assertSame([], $this->header('invoice', $docId));
        self::assertSame([], $this->resultLine($entryId)['dimensions']);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));

        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->centerType => $other], []);
        $this->refused('changed_after_apply', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, [$row([])], $oldAfter));
    }

    /** @return array<string,array{0:bool}> */
    public static function itemProjects(): array
    {
        return ['stejná zakázka položek' => [true], 'různé zakázky položek' => [false]];
    }

    /**
     * Faktura se dvěma položkami na různých výnosových účtech a s DPH. Stornovaný pár dostane
     * řádek po řádku totéž co živý zápis stejného dokladu a protizápis zrcadlí zápis. Různé
     * zakázky položek nese výnosový řádek účtu položky, společné řádky (311, 343) jen hlavičku.
     */
    #[DataProvider('itemProjects')]
    public function testTwoItemInvoiceWithVatMatchesLiveDocumentLineByLine(bool $sameProject): void
    {
        $center = $this->value($this->centerType, 'VAT-C');
        $p1 = $this->value($this->projectType, 'VAT-P1');
        $p2 = $sameProject ? $p1 : $this->value($this->projectType, 'VAT-P2');
        $post = function (int $docId): int {
            $pdo = $this->db->pdo();
            $pdo->prepare('UPDATE invoices SET total_without_vat = 1000, total_vat = 210, total_with_vat = 1210 WHERE id = ?')->execute([$docId]);
            foreach (['602', '604'] as $i => $account) {
                $pdo->prepare('UPDATE invoice_items SET revenue_account_code = ?, total_vat = 105, total_with_vat = 605, vat_rate_snapshot = 21 WHERE invoice_id = ? AND order_index = ?')
                    ->execute([$account, $docId, $i]);
            }
            return $this->posting->postDocument($this->supplierId, 'invoice', $docId, [
                ['account_code' => '311', 'side' => 'debit', 'amount' => 1210.0],
                ['account_code' => '602', 'side' => 'credit', 'amount' => 500.0],
                ['account_code' => '604', 'side' => 'credit', 'amount' => 500.0],
                ['account_code' => '343', 'side' => 'credit', 'amount' => 210.0],
            ], ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        };
        $liveDoc = $this->document('invoice', self::YEAR . '-03-10', 2);
        $live = $post($liveDoc);
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $post($docId);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $items = [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]];

        $liveSaved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $liveDoc, [$this->centerType => $center], $items);

        if (!$sameProject) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], $items);
            foreach ([[], [$this->projectType => $p1], [$this->projectType => $p2], []] as $no => $own) {
                self::assertEquals([$this->centerType => $center] + $own, $this->lines($entryId)[$no]['dimensions'], 'Řádek ' . $no);
            }
            self::assertSame($this->lines($entryId), $this->lines($reversalId));
            return;
        }
        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], $items);
        self::assertFalse($liveSaved['restamp']['needs_repost']);
        self::assertSame($liveSaved['restamp']['lines'] * 2, $saved['restamp']['lines'], 'Pár mění řádky zápisu i protizápisu.');
        self::assertSame(array_column($this->lines($live), 'dimensions'), array_column($this->lines($entryId), 'dimensions'));
        self::assertSame([$this->centerType => $center, $this->projectType => $p1] + [], $this->lines($entryId)[1]['dimensions'] + []);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    /** @return array<string,array{0:string}> */
    public static function productionCancelled(): array
    {
        return ['pokladní doklad' => ['cash_document'], 'ostatní položka' => ['other_item']];
    }

    /** Pokladní doklad a ostatní položka stornované vlastní službou (stav, zápis i protizápis tvoří produkční kód). */
    #[DataProvider('productionCancelled')]
    public function testDocumentCancelledByItsServiceCarriesDimensionsToPair(string $docType): void
    {
        $center = $this->value($this->centerType, 'SERVICE');
        $docId = $this->document($docType, self::YEAR . '-03-10');
        $entryId = $this->postFor($docType, $docId, self::YEAR . '-03-10');
        $table = self::CANCELLED[$docType][0];
        $this->db->pdo()->prepare("UPDATE {$table} SET journal_entry_id = ? WHERE id = ?")->execute([$entryId, $docId]);
        $container = Bootstrap::buildContainer();
        if ($docType === 'cash_document') {
            $container->get(CashDocumentService::class)->reverse($this->supplierId, $docId, ['reason' => 'Chyba', 'entry_date' => self::YEAR . '-03-12'], $this->userId);
        } else {
            $container->get(OtherItemService::class)->reverse($this->supplierId, $docId, 'Chyba', $this->userId, self::YEAR . '-03-12');
        }
        $status = (string) $this->db->pdo()->query("SELECT status FROM {$table} WHERE id = {$docId}")->fetchColumn();
        self::assertSame(self::CANCELLED[$docType][1], $status);
        $reversalId = (int) $this->db->pdo()->query('SELECT reversed_by FROM journal_entries WHERE id = ' . $entryId)->fetchColumn();
        self::assertGreaterThan(0, $reversalId);

        $this->dimensions->saveDocument($this->supplierId, $docType, $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
    }

    /** Přeúčtování přes DocumentRepostService a pak storno: mění se jen poslední pár, starší zůstává historií. */
    public function testRepostByServiceThenCancelChangesOnlyLastPair(): void
    {
        $center = $this->value($this->centerType, 'REPOST');
        $docId = $this->document('invoice', (self::YEAR - 1) . '-12-20');
        $old = $this->postFor('invoice', $docId, (self::YEAR - 1) . '-12-20');
        $this->periods->setStatus($this->previousPeriodId, $this->supplierId, 'closed');
        // Oprava z uzavřeného období padne na dnešek (storno + nový zápis).
        $this->periods->create($this->supplierId, (int) date('Y'), date('Y') . '-01-01', date('Y') . '-12-31');
        $repost = Bootstrap::buildContainer()->get(DocumentRepostService::class)->repost($this->supplierId, 'invoice', $docId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 1000.0],
        ], ['user_id' => $this->userId, 'posted_by' => $this->userId], true);
        $oldReversal = (int) $this->db->pdo()->query('SELECT reversed_by FROM journal_entries WHERE id = ' . $old)->fetchColumn();
        self::assertGreaterThan(0, $oldReversal, 'Přeúčtování z uzavřeného období stornovalo starý zápis: ' . json_encode($repost));
        $entryId = (int) $this->db->pdo()->query("SELECT id FROM journal_entries WHERE source_type = 'invoice' AND source_id = {$docId} AND reversed_by IS NULL")->fetchColumn();
        self::assertNotSame($old, $entryId);
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame($center, $this->resultLine($entryId)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($entryId), $this->lines($reversalId));
        self::assertSame([], $this->resultLine($old)['dimensions']);
        self::assertSame([], $this->resultLine($oldReversal)['dimensions']);
    }

    /** Hromadná akce ze seznamu přeskočí ručně upravené storno s kódem a hláškou, která jmenuje oba zápisy. */
    public function testBulkSkipsMismatchedPairWithReasonNamingEntries(): void
    {
        $center = $this->value($this->centerType, 'BULK-MM');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);
        [$okId, $okEntry] = $this->cancelled('invoice', self::YEAR . '-03-11');

        $res = $this->bulk([$docId, $okId], [$this->centerType => $center]);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        $skipped = array_values(array_filter((array) ($res['body']['skipped'] ?? []), static fn (array $s): bool => (int) ($s['id'] ?? 0) === $docId));
        self::assertCount(1, $skipped, json_encode($res['body']));
        self::assertSame('cancelled_pair_mismatch', $skipped[0]['reason_code'] ?? $skipped[0]['code'] ?? null);
        self::assertStringEndsWith('#' . $entryId . ', #' . $reversalId, (string) ($skipped[0]['message'] ?? ''));
        self::assertSame($center, $this->resultLine($okEntry)['dimensions'][$this->centerType] ?? null);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /**
     * Souběh: ruční úprava řádku protizápisu v deníku (jiné spojení, transakce otevřená) a uložení
     * dimenzí stornovaného dokladu. Uložení dokladu čeká na zámek, nic nepřepíše naslepo a po
     * dokončení ruční úpravy ji zachová (O2) a doplní dimenzi dokladu do obou zápisů páru.
     * Obě cesty serializuje už celofiremní kontext zápisu dimenzí (SystemDimensionWritePolicy::lockContext
     * a zámky období), ne až zámek řádků protizápisu; test hlídá výsledek, ne konkrétní zámek.
     */
    public function testSaveDocumentWaitsForConcurrentJournalLineEdit(): void
    {
        $center = $this->value($this->centerType, 'RACE-C');
        $manual = $this->value($this->projectType, 'RACE-P');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $line = $this->lineIds($reversalId)[1];
        $a = $this->db->pdo();
        $a->commit();
        $this->committed = true;
        $other = Connection::withoutSharedTestConnection(static function () {
            $c = Bootstrap::buildContainer();
            $c->get(Connection::class);
            return $c;
        });
        $this->other = $other->get(Connection::class);
        $b = $this->other->pdo();
        $b->beginTransaction();
        $other->get(DimensionService::class)->saveEntryLines($this->supplierId, $reversalId, [$line => [$this->projectType => $manual]]);

        $a->exec('SET SESSION innodb_lock_wait_timeout=1');
        $code = null;
        try {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        } catch (\Throwable $e) {
            for ($x = $e; $x !== null && $code === null; $x = $x->getPrevious()) {
                if ($x instanceof \PDOException) $code = (int) ($x->errorInfo[1] ?? 0);
            }
        }
        if ($a->inTransaction()) $a->rollBack();
        self::assertSame(1205, $code, 'Uložení dokladu čeká na zámek ruční úpravy deníku.');
        self::assertSame([], $this->header('invoice', $docId));
        $b->commit();

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame([$this->centerType => $center], $this->resultLine($entryId)['dimensions']);
        $expected = [$this->centerType => $center, $this->projectType => $manual];
        ksort($expected);
        self::assertSame($expected, $this->resultLine($reversalId)['dimensions'], 'Ruční úprava protizápisu zůstala a dimenze dokladu přibyla.');
    }

    /**
     * Obecná hromadná akce (běh nanečisto i provedení): ručně upravené storno přeskočí s kódem
     * a hláškou, která jmenuje oba zápisy (UI z ní ukáže čísla zápisů), ostatní doklad změní.
     */
    public function testGenericBulkOperationSkipsMismatchedPairWithEntryNumbers(): void
    {
        $center = $this->value($this->centerType, 'GEN-MM');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);
        [$okId, $okEntry, $okReversal] = $this->cancelled('invoice', self::YEAR . '-03-11');
        $operation = Bootstrap::buildContainer()->get(SetDimensionsOperation::class);
        $ctx = new BulkContext(0, $this->supplierId, $this->userId, 'invoices', [
            'dimensions' => [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center]], 'scope' => 'document',
        ], null);
        $row = static fn (int $id): array => ['source_type' => 'invoice', 'source_id' => $id, 'entry_date' => self::YEAR . '-03-10'];

        $skipped = $operation->evaluate($ctx, $row($docId));
        $dry = $operation->evaluate($ctx, $row($okId));
        $applied = $operation->apply($ctx, $dry);

        self::assertSame('skipped', $skipped['status']);
        self::assertSame('cancelled_pair_mismatch', $skipped['reason_code']);
        self::assertStringEndsWith('#' . $entryId . ', #' . $reversalId, (string) $skipped['message']);
        self::assertSame('applied', $applied['status'], json_encode($applied));
        self::assertSame($center, $this->resultLine($okEntry)['dimensions'][$this->centerType] ?? null);
        self::assertSame($this->lines($okEntry), $this->lines($okReversal));
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** @return array<string,array{0:bool}> */
    public static function claimedEntry(): array
    {
        return ['řádek zápisu' => [false], 'řádek protizápisu' => [true]];
    }

    /**
     * Řádek páru je zdrojem aktivní společné alokace: uložení se odmítne stejně (409
     * allocation_source_in_use, DimensionException, kterou hromadná akce přeskočí), ať je
     * vázaný řádek zápisu, nebo protizápisu, a nic se nezmění.
     */
    #[DataProvider('claimedEntry')]
    public function testAllocationClaimOnEitherPairEntryRefusesLikeEntry(bool $onReversal): void
    {
        $center = $this->value($this->centerType, 'CLAIM');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->claimLine($docId, $this->lineIds($onReversal ? $reversalId : $entryId)[1]);
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $e = $this->refused('allocation_source_in_use', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertSame(409, $e->httpStatus);
        // Zápisy páru z detailu stornovaného dokladu nenajdete, hláška je proto jmenuje.
        self::assertStringEndsWith('Zápis: #' . $entryId . ', #' . $reversalId, $e->getMessage());
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /**
     * Opravný zápis se dál opravuje: nová dvojice přeúčtovaná dalším opravným zápisem i na místě
     * (řádky dostanou nová id a jiný účet) nese dimenze dokladu dál.
     */
    public function testChainOfPairCorrectionsFollowsDocument(): void
    {
        $center = $this->value($this->centerType, 'CHAIN');
        [$docId, $entryId, $first] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $second = $this->repost($first, 2, '604', self::YEAR . '-04-30', self::YEAR . '-05-02');
        $inPlace = $this->pairs->repostPair($this->supplierId, $second, 2, ['debit_account_code' => '311', 'credit_account_code' => '343.100'], ['user_id' => $this->userId]);
        self::assertSame('in_place', $inPlace['mode']);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame(12, $saved['restamp']['lines']);
        $this->assertAllLines([$this->centerType => $center], [$entryId, $first, $second]);
    }

    /** Délka řetězu oprav není omezená: poslední opravný zápis dostane dimenzi stejně jako první. */
    public function testLongChainOfPairCorrectionsIsFollowedToItsEnd(): void
    {
        $center = $this->value($this->centerType, 'LONG');
        [$docId, , $entry] = $this->repostedPair(self::YEAR . '-01-01', self::YEAR . '-01-01', self::YEAR . '-01-02');
        for ($i = 2; $i <= 19; $i++) {
            $entry = $this->repost($entry, 2, $i % 2 === 0 ? '604' : '343.100', sprintf('%d-01-%02d', self::YEAR, $i), sprintf('%d-01-%02d', self::YEAR, $i + 1));
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entry]);
    }

    /** Dvojice protizápisu stornovaného dokladu přeúčtovaná opravným zápisem: dimenze dostane i on. */
    public function testCorrectionOfReversalPairFollowsDocument(): void
    {
        $center = $this->value($this->centerType, 'REV-CORR');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $entryId]);
        $reversalId = $this->cancel('invoice', $docId, $entryId, self::YEAR . '-03-20');
        $this->lockUntil(self::YEAR . '-03-31');
        $repost = $this->pairs->repostPair($this->supplierId, $reversalId, 1, ['debit_account_code' => '343.100', 'credit_account_code' => '311'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entryId, $reversalId, (int) $repost['entry_id']]);
    }

    /** Nová dvojice s ručně změněnou částkou neodpovídá dvojici, kterou nahradila: uložení se odmítne celé. */
    public function testReplacementPairWithChangedAmountIsRefused(): void
    {
        $center = $this->value($this->centerType, 'REPL');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 400 WHERE entry_id = ? AND pair_no = 2')->execute([$correctionId]);
        $before = [$this->lines($entryId), $this->lines($correctionId)];

        $e = $this->refused('pair_correction_mismatch', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertStringEndsWith('#' . $entryId . ', #' . $correctionId, $e->getMessage());
        self::assertSame($before, [$this->lines($entryId), $this->lines($correctionId)]);
    }

    /** Dvojice účtovaná červeným stornem (záporné MD i Dal) se s opravným zápisem spáruje podle částek se znaménkem. */
    public function testRedStornoPairMatchesItsCorrection(): void
    {
        $center = $this->value($this->centerType, 'RED-PAIR');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02', true);
        self::assertSame(2, (int) $this->db->pdo()->query('SELECT SUM(is_red_storno) FROM journal_entry_lines WHERE pair_no = 2 AND entry_id = ' . $correctionId)->fetchColumn(), 'Nová dvojice je celá červeným stornem.');

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entryId, $correctionId]);
    }

    /** Řádek opravného zápisu je zdrojem společné alokace: uložení se odmítne celé a jmenuje oba zápisy. */
    public function testAllocationClaimOnPairCorrectionRefusesDocument(): void
    {
        $center = $this->value($this->centerType, 'CLAIM-C');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->claimLine($docId, $this->lineIds($correctionId)[3]);
        $before = [$this->lines($entryId), $this->lines($correctionId)];

        $e = $this->refused('allocation_source_in_use', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));

        self::assertSame(409, $e->httpStatus);
        self::assertStringEndsWith('Zápis: #' . $entryId . ', #' . $correctionId, $e->getMessage());
        self::assertInstanceOf(\MyInvoice\Service\Accounting\PostingException::class, $e->getPrevious(), 'Příčina odmítnutí se neztratí.');
        self::assertNotSame([], $e->context['claims'] ?? [], 'Příloha s nárokem alokace se neztratí.');
        self::assertSame($before, [$this->lines($entryId), $this->lines($correctionId)]);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** Náhled i snímek hromadné akce ukazují řádky opravného zápisu; vrácení odhalí jeho pozdější změnu. */
    public function testPreviewAndBulkSnapshotCoverPairCorrection(): void
    {
        $center = $this->value($this->centerType, 'SNAP');
        $project = $this->value($this->projectType, 'SNAP-P');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $lineIds = [...$this->lineIds($entryId), ...$this->lineIds($correctionId)];
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center]];

        $preview = $this->dimensions->previewDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        self::assertSame($lineIds, array_column($preview['lines'], 'id'));
        self::assertSame([[$this->centerType => $center]], array_values(array_unique(array_column($preview['lines'], 'dimensions'), SORT_REGULAR)));

        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', true);
        self::assertSame($lineIds, self::snapshotLineIds($dry['after']));
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false, $dry['fingerprint_before']);
        self::assertSame($dry['fingerprint_after'], $applied['fingerprint_after']);

        $line = $lineIds[7];
        $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $center, $this->projectType => $project]);
        $this->refused('changed_after_apply', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after']));
        $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $center]);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after']);
        $this->assertAllLines([], [$entryId, $correctionId]);
    }

    /**
     * Otisk akce provedené dřív, než snímek nesl opravné zápisy: vrácení ho uzná, ostrý běh po starším
     * běhu nanečisto ne (změnil by řádky, které náhled neukázal).
     */
    public function testOldFingerprintWithoutPairCorrectionIsAcceptedOnlyByRollback(): void
    {
        $center = $this->value($this->centerType, 'OLD-C');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center]];
        $correctionLines = $this->lineIds($correctionId);
        $old = static fn (array $snapshot): string => DimensionService::snapshotFingerprint(array_values(array_filter(
            $snapshot, static fn (array $r): bool => !in_array($r['line_id'], $correctionLines, true))));
        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', true);

        $this->refused('changed_after_dry_run', fn () => $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false, $old($dry['before'])));
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false, $dry['fingerprint_before']);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $old($applied['after']));

        $this->assertAllLines([], [$entryId, $correctionId]);
    }

    /** Pravidlo povinné dimenze na účtu nové dvojice platí v hromadné akci i pro opravný zápis. */
    public function testBulkClearRespectsRequiredDimensionOnPairCorrection(): void
    {
        $center = $this->value($this->centerType, 'RULE');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '343', 'enforcement' => 'error']);

        $e = $this->refused('dimension_required', fn () => $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId,
            [['type_id' => $this->centerType, 'mode' => 'clear', 'value_id' => null]], 'document', false));

        self::assertNotSame([], $e->context['violations'] ?? [], 'Příloha chyby s porušenými pravidly se neztratí.');
        self::assertStringContainsString('#' . $correctionId, $e->getMessage(), 'Hláška jmenuje opravný zápis, který pravidlo porušil.');
        $this->assertAllLines([$this->centerType => $center], [$entryId, $correctionId]);
    }

    /** @return array<string,array{0:string}> */
    public static function staleCorrections(): array
    {
        return ['chybějící hodnota' => ['missing'], 'starší hodnota dokladu' => ['older'], 'hodnota, kterou doklad odebral' => ['removed']];
    }

    /** Hromadná akce jiného druhu nad zápisem dimenze neměnila: chybějící hodnota je starší stav a dorovná se. */
    public function testOtherBulkActionOnCorrectionIsNotManualEdit(): void
    {
        $center = $this->value($this->centerType, 'OTHER-OP');
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        foreach ($this->lineIds($correctionId) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, []);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO import_jobs (supplier_id, source, status, created_by, params) VALUES (?, 'bulk_action', 'completed', ?, ?)")
            ->execute([$this->supplierId, $this->userId, json_encode(['operation' => 'jina_operace'])]);
        (new \MyInvoice\Repository\AccountingBulkItemRepository($this->db))->insert((int) $pdo->lastInsertId(), $this->supplierId,
            ['source_type' => 'journal_entry', 'source_id' => $correctionId, 'entry_date' => self::YEAR . '-04-02', 'status' => 'applied']);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$correctionId]);
    }

    /**
     * Opravný zápis se starou hodnotou z doby, kdy se do něj změna dokladu nepromítala: uložení
     * dokladu beze změny ho dorovná podle dvojice.
     */
    #[DataProvider('staleCorrections')]
    public function testUnchangedSaveAlignsStalePairCorrection(string $case): void
    {
        $older = $this->value($this->centerType, 'STALE-1');
        $center = $this->value($this->centerType, 'STALE-2');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $header = $case === 'removed' ? [] : [$this->centerType => $center];
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $header, null);
        foreach ($this->lineIds($correctionId) as $line) {
            $this->assignments->replaceLineDimensions($this->supplierId, $line, $case === 'missing' ? [] : [$this->centerType => $older],
                [$this->centerType => ['origin' => 'explicit', 'ref' => 'document:invoice:' . $docId . ':0']]);
        }

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $header, null);

        self::assertFalse($saved['changed']);
        self::assertSame(4, $saved['restamp']['lines']);
        $this->assertAllLines($header, [$entryId, $correctionId]);
    }

    /** Dorovnání starší hodnoty nebrání uložení: opravný zápis v uzavřeném období zůstane, jak je. */
    public function testStalePairCorrectionInClosedPeriodDoesNotBlockUnchangedSave(): void
    {
        $center = $this->value($this->centerType, 'STALE-C');
        [$docId, $entryId, $correctionId] = $this->repostedPair((self::YEAR - 1) . '-12-10', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        foreach ($this->lineIds($correctionId) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, []);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame(0, $saved['restamp']['lines']);
        $this->assertAllLines([$this->centerType => $center], [$entryId]);
        $this->assertAllLines([], [$correctionId]);
    }

    /** @return array<string,array{0:string}> */
    public static function manualCorrectionEdits(): array
    {
        return ['jiná hodnota' => ['value'], 'odebraná hodnota' => ['cleared'], 'odebraná hromadnou akcí' => ['bulk'], 'jiný typ doplněný ručně' => ['type']];
    }

    /** Ruční úprava řádku v deníku (O2) není starší stav: uložení dokladu beze změny ji nechá. */
    #[DataProvider('manualCorrectionEdits')]
    public function testUnchangedSaveKeepsManualDifferenceOfPairCorrection(string $case): void
    {
        $center = $this->value($this->centerType, 'MAN-1');
        $other = $this->value($this->centerType, 'MAN-2');
        $project = $this->value($this->projectType, 'MAN-P');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        $line = $this->lineIds($correctionId)[3];
        if ($case === 'value') {
            $this->dimensions->saveEntryLines($this->supplierId, $correctionId, [$line => [$this->centerType => $other]]);
        } elseif ($case === 'cleared') {
            $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/accounting/dimensions/journal/' . $correctionId)
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
                ->withParsedBody(['lines' => [$line => []]]);
            self::assertSame(200, $this->action->saveJournal($request, new Psr7Response(), ['id' => (string) $correctionId])->getStatusCode());
        } elseif ($case === 'bulk') {
            $this->dimensions->saveEntryLines($this->supplierId, $correctionId, [$line => []]);
            $pdo = $this->db->pdo();
            $pdo->prepare("INSERT INTO import_jobs (supplier_id, source, status, created_by, params) VALUES (?, 'bulk_action', 'completed', ?, ?)")
                ->execute([$this->supplierId, $this->userId, json_encode(['operation' => SetDimensionsOperation::KEY])]);
            (new \MyInvoice\Repository\AccountingBulkItemRepository($this->db))->insert((int) $pdo->lastInsertId(), $this->supplierId,
                ['source_type' => 'journal_entry', 'source_id' => $correctionId, 'entry_date' => self::YEAR . '-04-02', 'status' => 'applied']);
        } else {
            // Typ, který doklad neurčuje, doplněný v deníku jen na opravném zápisu.
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $center, $this->projectType => $project],
                [$this->projectType => ['origin' => 'explicit', 'ref' => 'journal:' . $correctionId . ':' . $line]]);
        }
        $before = $this->lines($correctionId);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame(0, $saved['restamp']['lines']);
        self::assertSame($before, $this->lines($correctionId));
        $this->assertAllLines([$this->centerType => $center], [$entryId]);
    }

    /** @return array<string,array{0:string}> */
    public static function chainStates(): array
    {
        return ['další oprava má ruční hodnotu' => ['manual'], 'další oprava v uzavřeném období' => ['closed'], 'další oprava ručně změněná' => ['edited']];
    }

    /**
     * Dorovnání prvního opravného zápisu není změna, kterou by musel převzít i další: jeho ruční hodnotu
     * nepřepíše a uložení dokladu beze změny nic neodmítne.
     */
    #[DataProvider('chainStates')]
    public function testAlignedCorrectionDoesNotForceNextOne(string $case): void
    {
        $older = $this->value($this->centerType, 'AL-1');
        $center = $this->value($this->centerType, 'AL-2');
        $manual = $this->value($this->centerType, 'AL-3');
        [$docId, $entryId, $first] = $this->repostedPair((self::YEAR - 1) . '-11-10', (self::YEAR - 1) . '-11-30', (self::YEAR - 1) . '-12-02');
        $second = $this->repost($first, 2, '604', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        $this->stale([$first, $second], $older, $docId);
        if ($case === 'manual') {
            $this->dimensions->saveEntryLines($this->supplierId, $second, array_fill_keys($this->lineIds($second), [$this->centerType => $manual]));
        } elseif ($case === 'closed') {
            $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        } else {
            $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 400 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $second]);
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entryId, $first]);
        $this->assertAllLines([$this->centerType => $case === 'manual' ? $manual : $older], [$second]);
    }

    /** Změna dokladu se provede v celém řetězu oprav, nebo vůbec: odmítne ji i druhý opravný zápis. */
    public function testRefusalInSecondCorrectionLeavesWholeChain(): void
    {
        $center = $this->value($this->centerType, 'SECOND');
        [$docId, $entryId, $first] = $this->repostedPair((self::YEAR - 1) . '-11-10', (self::YEAR - 1) . '-11-30', (self::YEAR - 1) . '-12-02');
        $second = $this->repost($first, 2, '604', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');

        try {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
            self::fail('Druhý opravný zápis leží v uzavřeném období.');
        } catch (DimensionException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertStringContainsString('#' . $second, $e->getMessage());
        }

        $this->assertAllLines([], [$entryId, $first, $second]);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** @return array<string,array{0:array{origin:string,ref:?string}}> */
    public static function foreignOrigins(): array
    {
        return [
            'členění zdrojů neziskovky' => [['origin' => 'explicit', 'ref' => 'j6_bulk:7']],
            'členění zdrojů přes implikaci' => [['origin' => 'derived', 'ref' => 'j6_bulk:7:implication:1']],
            'modul' => [['origin' => 'module', 'ref' => 'offset:7']],
        ];
    }

    /** Hodnota, o které na opravném zápisu rozhodl někdo jiný než doklad, není jeho starší stav. */
    #[DataProvider('foreignOrigins')]
    public function testUnchangedSaveKeepsValueDecidedElsewhere(array $origin): void
    {
        $center = $this->value($this->centerType, 'FOR-1');
        $other = $this->value($this->centerType, 'FOR-2');
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        foreach ($this->lineIds($correctionId) as $line) {
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $other], [$this->centerType => $origin]);
        }

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame(0, $saved['restamp']['lines']);
        $this->assertAllLines([$this->centerType => $other], [$correctionId]);
    }

    /** @return array<string,array{0:bool}> */
    public static function drivingValues(): array
    {
        return ['zdroj implikace je ruční' => [true], 'zdroj implikace je z dokladu' => [false]];
    }

    /** Hodnota odvozená implikací jde se svým zdrojem na řádku: k ručnímu projektu patří i odvozené středisko. */
    #[DataProvider('drivingValues')]
    public function testDerivedValueFollowsItsSourceOnLine(bool $manual): void
    {
        $center = $this->value($this->centerType, 'IMP-1');
        $derived = $this->value($this->centerType, 'IMP-2');
        $project = $this->value($this->projectType, 'IMP-P');
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $header = [$this->centerType => $center] + ($manual ? [] : [$this->projectType => $project]);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $header, null);
        foreach ($this->lineIds($correctionId) as $line) {
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->projectType => $project, $this->centerType => $derived], [
                $this->projectType => ['origin' => 'explicit', 'ref' => $manual ? 'journal:' . $correctionId . ':' . $line : 'document:invoice:' . $docId . ':0'],
                $this->centerType => ['origin' => 'derived', 'ref' => 'implication:' . $project],
            ]);
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $header, null);

        ksort($header);
        $expected = $manual ? [$this->projectType => $project, $this->centerType => $derived] : $header;
        ksort($expected);
        $this->assertAllLines($expected, [$correctionId]);
    }

    /** @return array<string,array{0:bool}> */
    public static function prunedLogs(): array
    {
        return ['záznamy z doby zápisu promazané' => [true], 'záznamy z doby zápisu zůstaly' => [false]];
    }

    /** Bez auditní stopy z doby zápisu nejde vyloučit, že hodnotu někdo odebral ručně: zůstane, jak je. */
    #[DataProvider('prunedLogs')]
    public function testMissingValueOlderThanAuditTrailIsKept(bool $pruned): void
    {
        $center = $this->value($this->centerType, 'PRUNE');
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        foreach ($this->lineIds($correctionId) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, []);
        $this->db->pdo()->prepare('INSERT INTO app_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            ->execute(['activity_log_pruned', json_encode(['below_seq' => 1, 'before' => $pruned ? '2037-12-31 00:00:00' : '2001-01-01 00:00:00'])]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines($pruned ? [] : [$this->centerType => $center], [$correctionId]);
    }

    /** Protizápis stornovaného dokladu někdo stornoval: dimenze dokladu dostane i toto storno, i v náhledu a snímku. */
    public function testReversalOfReversalFollowsDocument(): void
    {
        $center = $this->value($this->centerType, 'REV-REV');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $again = $this->reverse($reversalId);
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center]];

        $preview = $this->dimensions->previewDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', true);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entryId, $reversalId, $again]);
        $lineIds = [...$this->lineIds($entryId), ...$this->lineIds($reversalId), ...$this->lineIds($again)];
        self::assertEqualsCanonicalizing($lineIds, array_column($preview['lines'], 'id'));
        self::assertEqualsCanonicalizing($lineIds, self::snapshotLineIds($dry['after']));
    }

    /** Poškozená vazba oprav zpět na starší zápis neshodí uložení beze změny; skutečná změna se odmítne. */
    public function testBackwardCorrectionLinkIsSkippedUnlessChanged(): void
    {
        $center = $this->value($this->centerType, 'BACK');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->db->pdo()->prepare('INSERT INTO journal_pair_reversals (supplier_id, entry_id, pair_no, reversal_entry_id, reversal_pair_no, replacement_pair_no) VALUES (?, ?, 1, ?, 2, NULL)')
            ->execute([$this->supplierId, $correctionId, $entryId]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], null);
        self::assertSame(0, $saved['restamp']['lines']);

        $e = $this->refused('pair_correction_mismatch', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));
        self::assertSame(409, $e->httpStatus);
        $this->assertAllLines([], [$entryId, $correctionId]);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function alreadyEditedLines(): array
    {
        return [
            'nová hodnota, oprava beze změny' => ['value', false], 'nová hodnota, oprava s ruční hodnotou' => ['value', true],
            'odebraná hodnota, oprava beze změny' => ['cleared', false], 'odebraná hodnota, oprava s ruční hodnotou' => ['cleared', true],
        ];
    }

    /**
     * Řádek zápisu má novou hodnotu dokladu z dřívější ruční úpravy, takže se uložením nemění. Opravný
     * zápis i protizápis ale nesou hodnotu dokladu před změnou a novou dostanou; vlastní ruční hodnota zůstane.
     */
    #[DataProvider('alreadyEditedLines')]
    public function testChangeAlreadyOnEntryStillReachesLinkedEntries(string $case, bool $manualOnLinked): void
    {
        $old = $this->value($this->centerType, 'ED-1');
        $new = $this->value($this->centerType, 'ED-2');
        $manual = $this->value($this->centerType, 'ED-3');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $target = $case === 'value' ? [$this->centerType => $new] : [];
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), $target));
        if ($manualOnLinked) {
            foreach ([$correctionId, $reversalId] as $id) {
                $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $manual]));
            }
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $target, null);

        $this->assertAllLines($target, [$entryId]);
        $this->assertAllLines($manualOnLinked ? [$this->centerType => $manual] : $target, [$correctionId, $reversalId]);
    }

    /** Vrácení hromadné akce obnoví i ruční hodnoty, které akce na navazujících zápisech přepsala, s jejich původem. */
    public function testBulkRestoreReturnsManualValuesOfLinkedEntries(): void
    {
        $old = $this->value($this->centerType, 'RES-1');
        $new = $this->value($this->centerType, 'RES-2');
        $manual = $this->value($this->centerType, 'RES-3');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        foreach ([$correctionId, $reversalId] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[1] => [$this->centerType => $manual]]);
        }
        $before = [$this->lines($entryId), $this->lines($correctionId), $this->lines($reversalId)];

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$entryId, $correctionId, $reversalId]);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after']);

        self::assertSame($before, [$this->lines($entryId), $this->lines($correctionId), $this->lines($reversalId)]);
    }

    /**
     * Hromadná akce nad dokladem, který hodnotu už má, dorovná opravný zápis: běh nanečisto to hlásí jako změnu
     * a pravidlo povinné dimenze porušené dorovnáním jiného typu ji nezablokuje.
     */
    public function testBulkReportsAlignmentAndIgnoresRuleBrokenOnlyByIt(): void
    {
        $older = $this->value($this->centerType, 'BA-1');
        $project = $this->value($this->projectType, 'BA-P');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->projectType => $project], null);
        foreach ($this->lineIds($correctionId) as $line) {
            $document = ['origin' => 'explicit', 'ref' => 'document:invoice:' . $docId . ':0'];
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->projectType => $project, $this->centerType => $older], [$this->projectType => $document, $this->centerType => $document]);
        }
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '343', 'enforcement' => 'error']);
        $operation = Bootstrap::buildContainer()->get(SetDimensionsOperation::class);
        $ctx = new BulkContext(0, $this->supplierId, $this->userId, 'invoices', [
            'dimensions' => [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project]], 'scope' => 'document',
        ], null);

        $dry = $operation->evaluate($ctx, ['source_type' => 'invoice', 'source_id' => $docId, 'entry_date' => self::YEAR . '-03-10']);
        self::assertSame('would_change', $dry['status'], json_encode($dry, JSON_UNESCAPED_UNICODE));
        $applied = $operation->apply($ctx, $dry);

        self::assertSame('applied', $applied['status'], json_encode($applied, JSON_UNESCAPED_UNICODE));
        $this->assertAllLines([$this->projectType => $project], [$entryId, $correctionId]);
    }

    /** Přeřazení dokladu k zakázce změní i řádky protizápisu a opravného zápisu, ručně přiřazená jiná zakázka zůstane. */
    public function testProjectReassignmentReachesLinkedEntries(): void
    {
        $pdo = $this->db->pdo();
        $projects = [];
        foreach (['Původní', 'Nová', 'Ruční'] as $name) {
            $pdo->prepare('INSERT INTO projects (client_id, name, currency_id) VALUES (?, ?, ?)')->execute([$this->clientId, $name, $this->currencyId]);
            $projects[] = (int) $pdo->lastInsertId();
        }
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $pdo->prepare("UPDATE journal_entry_lines SET project_id = ? WHERE supplier_id = ? AND entry_id IN (?, ?, ?)")->execute([$projects[0], $this->supplierId, $entryId, $correctionId, $reversalId]);
        $pdo->prepare('UPDATE invoices SET project_id = ? WHERE id = ?')->execute([$projects[0], $docId]);
        $manual = $this->lineIds($correctionId)[3];
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE id = ?')->execute([$projects[2], $manual]);

        $changed = $this->posting->restampProjectDimension($this->supplierId, 'invoice', $docId, $projects[1]);

        $count = count($this->lineIds($entryId)) + count($this->lineIds($reversalId)) + 3;
        self::assertSame($count, $changed);
        self::assertSame(array_fill(0, count($this->lineIds($reversalId)), $projects[1]), array_map('intval', $this->column($reversalId, 'project_id')));
        self::assertSame([$projects[1], $projects[1], $projects[1], $projects[2]], array_map('intval', $this->column($correctionId, 'project_id')));
    }

    /** Úhrada v pokladně se přerazítkuje i se svým opravným zápisem: náhled ho neuvádí jako řádek dokladu, pravidla ho hlídají. */
    public function testCashPaymentCorrectionFollowsPaidDocument(): void
    {
        $center = $this->value($this->centerType, 'PAY');
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        $this->assertAllLines([$this->centerType => $center], [$entryId, $payment, $correction]);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '343', 'enforcement' => 'error']);
        $e = $this->refused('dimension_required', fn () => $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId,
            [['type_id' => $this->centerType, 'mode' => 'clear', 'value_id' => null]], 'document', false));
        self::assertStringContainsString('#' . $correction, $e->getMessage());
        $this->assertAllLines([$this->centerType => $center], [$entryId, $payment, $correction]);
    }

    /** Navazující zápisy se hledají jen v deníku vlastní firmy. */
    public function testLinkedEntriesAreScopedToSupplier(): void
    {
        [, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $linked = new \MyInvoice\Service\Accounting\Dimension\LinkedEntryDimensions($this->db);

        self::assertSame([$correctionId], $linked->correctionEntryIds($this->supplierId, [$entryId]));
        self::assertSame([], $linked->correctionEntryIds($this->supplier('Jiná firma s.r.o.'), [$entryId]));
    }

    /** @return array<string,array{0:list<string>}> */
    public static function postedItemAccounts(): array
    {
        return ['položky na různých účtech' => [['602', '604']], 'položky na stejném účtu' => [['602', '602']]];
    }

    /**
     * Vydaná faktura zaúčtovaná s různými zakázkami položek: každou nese vlastní řádek, změna střediska
     * v hlavičce i uložení beze změny proto projdou i po stornu.
     *
     * @param list<string> $accounts
     */
    #[DataProvider('postedItemAccounts')]
    public function testHeaderChangeKeepsItemsOfCancelledInvoice(array $accounts): void
    {
        [$a, $b] = [$this->value($this->centerType, 'IT-A'), $this->value($this->centerType, 'IT-B')];
        [$p1, $p2] = [$this->value($this->projectType, 'IT-1'), $this->value($this->projectType, 'IT-2')];
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        foreach ($accounts as $i => $account) {
            $this->db->pdo()->prepare('UPDATE invoice_items SET revenue_account_code = ? WHERE invoice_id = ? AND order_index = ?')->execute([$account, $docId, $i]);
        }
        $items = [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]];
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $a], $items);
        // Skutečný předpis: na různých účtech řádek na účet, na společném účtu ho rozdělí zakázky položek.
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, $this->posting->buildFromInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertCount(3, $this->lines($entryId));
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        foreach ([$a, $b] as $center) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], $items);
            $expected = [[], [$this->projectType => $p1], [$this->projectType => $p2]];
            foreach ([$entryId, $reversalId] as $id) {
                foreach ($this->lines($id) as $no => $line) self::assertEquals([$this->centerType => $center] + $expected[$no], $line['dimensions'], 'Zápis #' . $id . ', řádek ' . $no);
            }
        }
    }

    /** Položky, které se liší v zakázce na jediném nerozděleném řádku, nebrání změně jiného typu ani uložení beze změny. */
    public function testUnsplitItemsDoNotBlockOtherTypeOfCancelledDocument(): void
    {
        $center = $this->value($this->centerType, 'UN-C');
        $legacy = $this->value($this->projectType, 'UN-L');
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->projectType => $legacy]]);
        $items = [1 => [$this->projectType => $this->value($this->projectType, 'UN-1')], 2 => [$this->projectType => $this->value($this->projectType, 'UN-2')]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [], $items);
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        foreach ([[], [$this->centerType => $center]] as $header) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, $header, $items);
            foreach ([$entryId, $reversalId] as $id) {
                self::assertEquals($header, $this->lines($id)[0]['dimensions']);
                self::assertEquals($header + [$this->projectType => $legacy], $this->lines($id)[1]['dimensions'], 'Zakázku řádku doklad nemění.');
            }
        }
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function mixedSplits(): array
    {
        return [
            'živý, rozpad na položce' => [false, false], 'živý, rozpad na hlavičce' => [false, true],
            'stornovaný, rozpad na položce' => [true, false], 'stornovaný, rozpad na hlavičce' => [true, true],
        ];
    }

    /** Typ má na dokladu hodnotu i rozpad (hlavička a položka): odebrání všeho ho z řádků odebere celý. */
    #[DataProvider('mixedSplits')]
    public function testRemovedTypeWithValueAndSplitLeavesAllLines(bool $cancelled, bool $splitOnHeader): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'MX-A'), $this->value($this->centerType, 'MX-B'), $this->value($this->centerType, 'MX-C')];
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $shares = [$this->centerType => [['value_id' => $b, 'share' => 0.5], ['value_id' => $c, 'share' => 0.5]]];
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId,
            $splitOnHeader ? [] : [$this->centerType => $a], $splitOnHeader ? [1 => [$this->centerType => $a]] : [], false, [$splitOnHeader ? 0 : 1 => $shares]);
        $posted = $this->lines($entryId);
        self::assertNotSame([], array_filter(array_column($posted, 'dimensions')), 'Některý řádek nese hodnotu.');
        self::assertNotSame([], array_filter(array_column($posted, 'splits')), 'Některý řádek nese rozpad.');
        $entries = [$entryId, ...($cancelled ? [$this->cancel('invoice', $docId, $entryId)] : [])];

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [], false, []);

        foreach ($entries as $id) {
            foreach ($this->lines($id) as $line) self::assertSame([[], []], [$line['dimensions'], $line['splits']]);
        }
    }

    /** @return array<string,array{0:string}> */
    public static function stalePairs(): array
    {
        return ['hodnota ze starší verze dokladu' => ['document'], 'ruční hodnota' => ['manual']];
    }

    /** Pár, který minula starší změna dokladu, přijde i o hodnotu, kterou měl doklad předtím; ruční zůstane. */
    #[DataProvider('stalePairs')]
    public function testRemovedTypeReleasesOlderDocumentValueOfPair(string $case): void
    {
        [$a, $b] = [$this->value($this->centerType, 'SP-A'), $this->value($this->centerType, 'SP-B')];
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        if ($case === 'document') {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $a], null);
        } else {
            $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), [$this->centerType => $a]));
        }
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->centerType => $b], []);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], null);

        $this->assertAllLines($case === 'document' ? [] : [$this->centerType => $a], [$entryId, $reversalId]);
    }

    /** Hodnotu položky, kterou uživatel doplnil i na rozvahový řádek, uložení beze změny neodebere. */
    public function testUnchangedSaveKeepsItemValueAddedByHandToPair(): void
    {
        $center = $this->value($this->centerType, 'HAND');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $items = [1 => [$this->centerType => $center]];
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $items);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        foreach ([$entryId, $reversalId] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $center]));
        }

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $items);

        self::assertSame(0, $saved['restamp']['lines']);
        $this->assertAllLines([$this->centerType => $center], [$entryId, $reversalId]);
    }

    /** Ručně upravené storno: když uživatel podle hlášky opraví řádky obou zápisů, doklad už stejnou hodnotu přijme. */
    public function testEditedReversalAcceptsDocumentAfterLinesAreAligned(): void
    {
        $center = $this->value($this->centerType, 'ALIGNED');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);
        $this->refused('cancelled_pair_mismatch', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null));
        foreach ([$entryId, $reversalId] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $center]));
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);

        self::assertSame([$this->centerType => $center], $this->header('invoice', $docId));
        $this->assertAllLines([$this->centerType => $center], [$entryId, $reversalId]);
    }

    /** Zápis i první oprava mají novou hodnotu z ruční úpravy: druhá oprava s hodnotou dokladu před změnou ji převezme. */
    public function testChangeAlreadyOnFirstCorrectionReachesNextOne(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'NX-1'), $this->value($this->centerType, 'NX-2')];
        [$docId, $entryId, $first] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $second = $this->repost($first, 2, '604', self::YEAR . '-04-30', self::YEAR . '-05-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        foreach ([$entryId, $first] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $new]));
        }

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $new], null);

        $this->assertAllLines([$this->centerType => $new], [$entryId, $first, $second]);
    }

    /** Totéž u úhrady: zápis úhrady má novou hodnotu ručně, jeho opravný zápis ji převezme. */
    public function testChangeAlreadyOnPaymentReachesItsCorrection(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'PX-1'), $this->value($this->centerType, 'PX-2')];
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->dimensions->saveEntryLines($this->supplierId, $payment, array_fill_keys($this->lineIds($payment), [$this->centerType => $new]));

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $new], null);

        $this->assertAllLines([$this->centerType => $new], [$entryId, $payment, $correction]);
    }

    /** Vrácení hromadné akce obnoví ruční hodnotu opravného zápisu úhrady; co na něm uživatel upravil až po akci, zůstane. */
    public function testBulkRestoreReturnsManualValueOfPaymentCorrection(): void
    {
        [$old, $new, $manual] = [$this->value($this->centerType, 'PR-1'), $this->value($this->centerType, 'PR-2'), $this->value($this->centerType, 'PR-3')];
        $later = $this->value($this->projectType, 'PR-P');
        [$docId, , , $correction] = $this->paidWithCorrection();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->dimensions->saveEntryLines($this->supplierId, $correction, array_fill_keys($this->lineIds($correction), [$this->centerType => $manual]));
        $before = $this->lines($correction);
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]];

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$correction]);
        self::assertContains($this->lineIds($correction)[0], array_column($applied['after'], 'line_id'), 'Snímek řádek opravného zápisu ukazuje.');
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);
        self::assertSame($before, $this->lines($correction));

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, $change, 'document', false);
        $this->dimensions->saveEntryLines($this->supplierId, $correction, array_fill_keys($this->lineIds($correction), [$this->centerType => $new, $this->projectType => $later]));
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);
        foreach ($this->lines($correction) as $line) self::assertEquals([$this->centerType => $manual, $this->projectType => $later], $line['dimensions']);
    }

    /** Akce dorovnala povinnou dimenzi opravného zápisu; její vrácení do původního stavu pravidlo nezablokuje. */
    public function testBulkRestoreOfAlignedCorrectionIsNotBlockedByRule(): void
    {
        $center = $this->value($this->centerType, 'RR-C');
        $project = $this->value($this->projectType, 'RR-P');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], null);
        foreach ($this->lineIds($correctionId) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, []);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '343', 'enforcement' => 'error']);

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project]], 'document', false);
        foreach ($this->lines($correctionId) as $line) self::assertEquals([$this->centerType => $center, $this->projectType => $project], $line['dimensions']);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after']);

        $this->assertAllLines([], [$correctionId]);
        $this->assertAllLines([$this->centerType => $center], [$entryId]);
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function restoredStates(): array
    {
        return ['vlastní hodnota, stornovaný' => [true, true], 'prázdno, stornovaný' => [false, true], 'vlastní hodnota, živý' => [true, false]];
    }

    /**
     * Středisko, které doklad nezná, nese (nebo postrádá) zápis, opravný zápis i protizápis. Akce ho přepíše a pravidlo ho mezitím
     * udělá povinným; vrácení ho na všech obnoví ze snímku, i prázdné, a i když se původní hodnota mezitím uzavřela.
     */
    #[DataProvider('restoredStates')]
    public function testBulkRestoreReturnsValuesDocumentDoesNotKnow(bool $filled, bool $cancelled): void
    {
        [$own, $new] = [$this->value($this->centerType, 'NK-1'), $this->value($this->centerType, 'NK-2')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $chain = [$entryId, $correctionId];
        if ($cancelled) $chain = [...$chain, $this->cancel('invoice', $docId, $entryId), ...$this->reversalsOf($correctionId)];
        foreach ($filled ? $chain : [] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $own]));
        }
        $before = array_map($this->lines(...), $chain);

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], $chain);
        if ($cancelled) {
            foreach (['311', '343', '6'] as $mask) {
                (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                    ['dimension_type_id' => $this->centerType, 'account_mask' => $mask, 'enforcement' => 'error']);
            }
        }
        $this->db->pdo()->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$own]);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, array_map($this->lines(...), $chain));
    }

    /** Živý doklad z MyÚčta přeúčtovat jde: povinnou dimenzi, která mu před akcí chyběla, vrácení neodebere. */
    public function testBulkRestoreOfLiveDocumentKeepsRequiredDimension(): void
    {
        $new = $this->value($this->centerType, 'LV-1');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '6', 'enforcement' => 'error']);

        $this->refused('dimension_required', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']));

        $this->assertAllLines([$this->centerType => $new], [$entryId]);
        self::assertSame([$this->centerType => $new], $this->header('invoice', $docId));
    }

    /**
     * Živá faktura z MyÚčta s ručním střediskem z deníku a hromadná akce, která ho přepsala.
     *
     * @return array{0:int,1:int,2:list<array<string,mixed>>,3:array<string,mixed>,4:int} doklad, zápis, řádky před akcí, výsledek akce, hodnota z akce
     */
    private function overwrittenManualValue(): array
    {
        [$own, $new] = [$this->value($this->centerType, 'LM-1'), $this->value($this->centerType, 'LM-2')];
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), [$this->centerType => $own]));
        $before = $this->lines($entryId);
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$entryId]);
        return [$docId, $entryId, $before, $applied, $new];
    }

    /** Živý doklad bez oprav: ruční hodnotu z deníku, kterou akce přepsala, vrácení obnoví i s původem. */
    public function testBulkRestoreReturnsManualValueOfLiveDocument(): void
    {
        [$docId, $entryId, $before, $applied] = $this->overwrittenManualValue();

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, $this->lines($entryId));
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** Snímek akce provedené před nasazením nenese původ hodnot, zápisy ani úhrady: ruční hodnotu z něj vrácení obnoví taky. */
    public function testBulkRestoreReturnsManualValueOfLiveDocumentFromOldSnapshot(): void
    {
        [$docId, $entryId, $before, $applied] = $this->overwrittenManualValue();
        $old = static fn (array $rows): array => array_map(static fn (array $r): array => array_diff_key($r, array_flip(['payments', 'entry_id', 'origins', 'split_origins', 'linked'])), $rows);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $old($applied['before']), $applied['fingerprint_after'], $old($applied['after']));

        self::assertSame(array_column($before, 'dimensions'), array_column($this->lines($entryId), 'dimensions'));
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** Zápis hodnotu dokladu nenesl a pravidlo ji mezitím vyžaduje: vrácení ji doplní z vráceného dokladu, i na opravný zápis. */
    public function testBulkRestoreOfLiveDocumentFillsRequiredDimensionFromDocument(): void
    {
        [$own, $new, $project] = [$this->value($this->centerType, 'LF-1'), $this->value($this->centerType, 'LF-2'), $this->value($this->projectType, 'LF-P')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        // Zakázku ani středisko dokladu řádky nenesou; povinné bude jen středisko, a jen na výnosech.
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->centerType => $own, $this->projectType => $project], []);
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new, $this->projectType => $project], [$entryId]);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '6', 'enforcement' => 'error']);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        $filled = [$this->centerType => $own];
        self::assertSame([[], $filled, [], $filled], array_column($this->lines($entryId), 'dimensions'));
        $accounts = $this->db->pdo()->query('SELECT a.account_code FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id WHERE l.entry_id = ' . $correctionId . ' ORDER BY l.line_no, l.id')->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('604', $accounts);
        foreach (array_column($this->lines($correctionId), 'dimensions') as $i => $dims) self::assertSame(str_starts_with((string) $accounts[$i], '311') ? [] : $filled, $dims, (string) $accounts[$i]);
    }

    /** @return array<string,array{0:bool}> */
    public static function documentsWithRequiredTypes(): array
    {
        return ['doklad má oba typy' => [true], 'doklad má jen jeden' => [false]];
    }

    /** Dva povinné typy, které řádky nenesly: doplní se oba, nebo se vrácení odmítne celé. */
    #[DataProvider('documentsWithRequiredTypes')]
    public function testBulkRestoreFillsAllRequiredTypesOrNone(bool $both): void
    {
        [$own, $new] = [$this->value($this->centerType, 'RT-1'), $this->value($this->centerType, 'RT-2')];
        [$project, $otherProject] = [$this->value($this->projectType, 'RT-P1'), $this->value($this->projectType, 'RT-P2')];
        [$docId, $entryId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $header = [$this->centerType => $own] + ($both ? [$this->projectType => $project] : []);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, $header, []);
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new],
            ['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $otherProject]], 'document', false);
        $set = [$this->centerType => $new, $this->projectType => $otherProject];
        $this->assertAllLines($set, [$entryId]);
        foreach ([$this->centerType, $this->projectType] as $typeId) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $typeId, 'account_mask' => '6', 'enforcement' => 'error']);
        }
        $restore = fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        if ($both) {
            $restore();
            // Oba řádky výnosů (602 i 604) dostanou oba typy, řádky 311 zůstanou prázdné.
            self::assertEquals([[], $header, [], $header], array_column($this->lines($entryId), 'dimensions'));
            return;
        }
        $e = $this->refused('dimension_required', $restore);
        self::assertStringEndsWith('Zápis: #' . $entryId, $e->getMessage());
        $this->assertAllLines($set, [$entryId]);
        self::assertEquals($set, $this->header('invoice', $docId));
    }

    /** Karta majetku s odpisem: ruční hodnoty všech jejích zápisů vrácení obnoví i s původem. */
    public function testBulkRestoreReturnsManualValuesOfAssetEntries(): void
    {
        $pdo = $this->db->pdo();
        [$own, $other, $new] = [$this->value($this->centerType, 'AR-1'), $this->value($this->centerType, 'AR-2'), $this->value($this->centerType, 'AR-3')];
        $pdo->prepare("INSERT INTO assets (supplier_id, inventory_number, name, input_price, acquisition_date, put_into_use_date, status, asset_account_code, accumulated_account_code)
            VALUES (?, 'SYN-2', 'Stroj', 1000, ?, ?, 'in_use', '022', '082')")->execute([$this->supplierId, self::YEAR . '-03-10', self::YEAR . '-03-10']);
        $assetId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO depreciation_entries (supplier_id, asset_id, kind, fiscal_year, amount, full_amount, residual_value_end, status) VALUES (?, ?, 'accounting', ?, 100, 100, 900, 'posted')")->execute([$this->supplierId, $assetId, self::YEAR]);
        $depreciationId = (int) $pdo->lastInsertId();
        $meta = ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId];
        $entries = [];
        foreach ([['asset', $assetId, '022', '042', 1000.0, $own], ['depreciation', $depreciationId, '551', '082', 100.0, $other]] as [$source, $sourceId, $debit, $credit, $amount, $value]) {
            $entries[] = $id = $this->posting->postDocument($this->supplierId, $source, $sourceId, [
                ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount], ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount]], $meta);
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), [$this->centerType => $value]));
        }
        $before = array_map($this->lines(...), $entries);
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'asset', $assetId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], $entries);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'asset', $assetId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, array_map($this->lines(...), $entries));
    }

    /** Akce z doby, kdy se dimenze do stornovaného páru nepromítaly: ruční hodnotu na páru její vrácení nepřepíše, ostatní řádky srovná. */
    public function testRollbackOfOldActionKeepsManualValueOfPair(): void
    {
        [$own, $manual, $new] = [$this->value($this->centerType, 'OM-1'), $this->value($this->centerType, 'OM-2'), $this->value($this->centerType, 'OM-3')];
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        foreach ([$entryId, $reversalId] as $id) $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[0] => [$this->centerType => $manual]]);
        $row = fn (int $value): array => ['kind' => 'header', 'no' => 0, 'line_id' => null, 'dimensions' => [$this->centerType => $value], 'splits' => []];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->centerType => $new], []);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, [$row($own)], DimensionService::snapshotFingerprint([$row($new)]));

        self::assertSame([$this->centerType => $own], $this->header('invoice', $docId));
        foreach ([$entryId, $reversalId] as $id) {
            $values = array_map(static fn (array $line): int => array_first($line['dimensions']) ?? 0, $this->lines($id));
            self::assertSame([$manual, ...array_fill(0, count($values) - 1, $own)], $values);
        }
    }

    /** @return array<string,array{0:bool}> */
    public static function closedRestores(): array
    {
        return ['stornovaný doklad' => [true], 'živý doklad' => [false]];
    }

    /** Vrácení, kterému brání uzavřené období zápisu, se odmítne celé a řekne, o který zápis jde. */
    #[DataProvider('closedRestores')]
    public function testRefusedBulkRestoreNamesEntry(bool $cancelled): void
    {
        $new = $this->value($this->centerType, 'RN-1');
        [$docId, $entryId, $correctionId] = $this->repostedPair((self::YEAR - 1) . '-12-10', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        $chain = [$entryId, $correctionId, ...($cancelled ? [$this->cancel('invoice', $docId, $entryId, self::YEAR . '-02-01')] : [])];
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], $chain);
        $this->periods->setStatus($this->previousPeriodId, $this->supplierId, 'closed');

        $e = $this->refused('period_not_open', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']));

        self::assertStringEndsWith('Zápis: #' . $entryId, $e->getMessage());
        $this->assertAllLines([$this->centerType => $new], $chain);
        self::assertSame([$this->centerType => $new], $this->header('invoice', $docId));
    }

    /** @return array<string,array{0:string}> */
    public static function laterChanges(): array
    {
        return ['úprava řádku v deníku' => ['journal'], 'přeúčtování dokladu' => ['repost']];
    }

    /** Řádky živého dokladu se od akce změnily (úprava v deníku, nové řádky po přeúčtování): vrácení se odmítne a nic nepřepíše. */
    #[DataProvider('laterChanges')]
    public function testBulkRestoreRefusesLiveDocumentChangedAfterAction(string $change): void
    {
        [$docId, $entryId, , $applied, $new] = $this->overwrittenManualValue();
        if ($change === 'journal') {
            $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->centerType => $this->value($this->centerType, 'LM-3')]]);
            $live = $entryId;
        } else {
            $this->posting->reverse($this->supplierId, $entryId, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
            $live = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
            self::assertNotSame($entryId, $live);
        }
        $before = $this->lines($live);

        $this->refused('changed_after_apply', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']));

        self::assertSame($before, $this->lines($live));
        self::assertSame([$this->centerType => $new], $this->header('invoice', $docId));
    }

    /** @return array<string,array{0:string}> */
    public static function journalSides(): array
    {
        return ['protizápis' => ['reversal'], 'opravný zápis' => ['correction'], 'živý zápis' => ['live']];
    }

    /** Hromadná úprava řádků v deníku: protizápisu a opravnému zápisu smí po vrácení povinná dimenze zase chybět, živému zápisu ne. */
    #[DataProvider('journalSides')]
    public function testJournalRestoreAllowsMissingRequiredDimensionOnlyOnLinkedEntry(string $side): void
    {
        $new = $this->value($this->centerType, 'JR-1');
        if ($side === 'correction') {
            [, , $id] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        } else {
            $docId = $this->document('invoice', self::YEAR . '-03-10');
            $id = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
            if ($side === 'reversal') $id = $this->cancel('invoice', $docId, $id);
        }
        $applied = $this->dimensions->bulkPatchEntryLines($this->supplierId, $id, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], [], false);
        $this->assertAllLines([$this->centerType => $new], [$id]);
        $rules = new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db);
        $rules->create($this->supplierId, ['dimension_type_id' => $this->centerType, 'account_mask' => '6', 'enforcement' => 'error']);
        $restore = fn () => $this->dimensions->bulkRestoreEntryLines($this->supplierId, $id, $applied['before'], $applied['fingerprint_after']);

        $side === 'live' ? $this->refused('dimension_required', $restore) : $restore();

        $this->assertAllLines($side === 'live' ? [$this->centerType => $new] : [], [$id]);
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function manualPairEdits(): array
    {
        return ['změna jiného typu' => [true, true], 'uložení beze změny' => [true, false],
            'odebraná hodnota, změna jiného typu' => [false, true], 'odebraná hodnota, uložení beze změny' => [false, false]];
    }

    /** Hodnotu, kterou uživatel v deníku změnil (nebo odebral) na obou zápisech páru, přepíše až změna téhož typu na dokladu. */
    #[DataProvider('manualPairEdits')]
    public function testManualValueOfDocumentTypeOnPairIsKept(bool $filled, bool $other): void
    {
        [$x, $y, $z] = [$this->value($this->centerType, 'MP-X'), $this->value($this->centerType, 'MP-Y'), $this->value($this->centerType, 'MP-Z')];
        $project = $this->value($this->projectType, 'MP-P');
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $x], null);
        $manual = $filled ? [$this->centerType => $z] : [];
        foreach ([$entryId, $reversalId] as $id) {
            $this->dimensions->saveEntryLines($this->supplierId, $id, array_fill_keys($this->lineIds($id), $manual));
            // Prázdnou hodnotu pozná jen záznam o úpravě, který píše akce deníku.
            $this->db->pdo()->prepare("INSERT INTO activity_log (supplier_id, action, entity_type, entity_id) VALUES (?, 'dimension.journal_lines_updated', 'dimension', ?)")->execute([$this->supplierId, $id]);
        }
        $added = $other ? [$this->projectType => $project] : [];

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $x] + $added, null);
        $this->assertAllLines($manual + $added, [$entryId, $reversalId]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $y] + $added, null);
        $this->assertAllLines([$this->centerType => $y] + $added, [$entryId, $reversalId]);
    }

    /** Položky měly rozpad a nic, obě dostanou stejnou hodnotu: opravný zápis řádku, který ji už nese ručně, prázdný nezůstane. */
    public function testCorrectionOfEmptyItemNextToSplitItemFollowsManualLine(): void
    {
        [$a, $b, $v] = [$this->value($this->centerType, 'SE-A'), $this->value($this->centerType, 'SE-B'), $this->value($this->centerType, 'SE-V')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [], splits:
            [1 => [$this->centerType => [['value_id' => $a, 'share' => 0.6], ['value_id' => $b, 'share' => 0.4]]]]);
        $line = $this->lineIds($entryId)[3];
        $this->db->pdo()->prepare('DELETE FROM journal_entry_line_dimension_splits WHERE supplier_id = ? AND line_id IN (' . implode(',', [$line, ...$this->lineIds($correctionId)]) . ')')->execute([$this->supplierId]);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$line => [$this->centerType => $v]]);
        self::assertSame([[], []], array_map(fn (int $i): array => $this->lines($correctionId)[$i]['dimensions'], [1, 3]));

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->centerType => $v], 2 => [$this->centerType => $v]], splits: []);

        self::assertSame([$this->centerType => $v], $this->lines($entryId)[3]['dimensions']);
        self::assertContains([$this->centerType => $v], array_column($this->lines($correctionId), 'dimensions'));
    }

    /** Úhrada stornovaného dokladu i její opravný zápis: vrácení je vrátí prázdné, i když je středisko mezitím povinné. */
    public function testBulkRestoreEmptiesPaymentAndItsCorrectionDespiteRequiredDimension(): void
    {
        $new = $this->value($this->centerType, 'PE-1');
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $chain = [$entryId, $this->cancel('invoice', $docId, $entryId), $payment, $correction];
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], $chain);
        foreach (['211', '311', '343'] as $mask) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $this->centerType, 'account_mask' => $mask, 'enforcement' => 'error']);
        }

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        $this->assertAllLines([], $chain);
    }

    /** Povinná dimenze, která navazujícím zápisům chyběla už před uložením, změně jiného typu nebrání; odebrat ji nejde. */
    public function testMissingRequiredDimensionOfLinkedEntriesDoesNotBlockOtherType(): void
    {
        [$center, $project] = [$this->value($this->centerType, 'MR-C'), $this->value($this->projectType, 'MR-P')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $chain = [$entryId, $correctionId, $this->cancel('invoice', $docId, $entryId), ...$this->reversalsOf($correctionId)];
        foreach (['311', '343', '6'] as $mask) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $this->centerType, 'account_mask' => $mask, 'enforcement' => 'error']);
        }

        $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project]], 'document', false);
        $this->assertAllLines([$this->projectType => $project], $chain);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center, $this->projectType => $project], null);
        $this->refused('dimension_required', fn () => $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId,
            [['type_id' => $this->centerType, 'mode' => 'clear', 'value_id' => null]], 'document', false));
        $this->assertAllLines([$this->centerType => $center, $this->projectType => $project], $chain);
    }

    /** Běžná úprava protizápisu v deníku povinnou hodnotu odebrat nesmí. */
    public function testJournalEditCannotRemoveRequiredDimensionFromReversal(): void
    {
        $center = $this->value($this->centerType, 'JE-1');
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $reversalId = $this->cancel('invoice', $docId, $this->postFor('invoice', $docId, self::YEAR . '-03-10'));
        $lines = $this->lineIds($reversalId);
        $this->dimensions->saveEntryLines($this->supplierId, $reversalId, array_fill_keys($lines, [$this->centerType => $center]));
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '6', 'enforcement' => 'error']);

        $this->refused('dimension_required', fn () => $this->dimensions->saveEntryLines($this->supplierId, $reversalId, array_fill_keys($lines, [])));
        $this->refused('dimension_required', fn () => $this->dimensions->bulkPatchEntryLines($this->supplierId, $reversalId,
            [['type_id' => $this->centerType, 'mode' => 'clear', 'value_id' => null]], ['311', '6'], false));

        $this->assertAllLines([$this->centerType => $center], [$reversalId]);
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function sharedPaymentValues(): array
    {
        return ['z obou dokladů' => [true, true], 'z obou dokladů, akce se stejnou hodnotou' => [true, false],
            'ručně v deníku' => [false, true], 'ručně v deníku, akce se stejnou hodnotou' => [false, false]];
    }

    /**
     * Společná platba stornovaného a živého dokladu nese povinné středisko. Akce na stornovaném a její vrácení ji o něj nepřipraví,
     * i když ho nese jen živý doklad a na platbě je ručně.
     */
    #[DataProvider('sharedPaymentValues')]
    public function testBulkRestoreKeepsRequiredDimensionOfSharedPayment(bool $fromDocuments, bool $different): void
    {
        [$own, $new] = [$this->value($this->centerType, 'SP-1'), $this->value($this->centerType, 'SP-2')];
        [[$first, $second], $payment, [$entryId]] = $this->sharedPayment();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $second, [$this->centerType => $own], null);
        if ($fromDocuments) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $first, [$this->centerType => $own], null);
        } else {
            $this->dimensions->saveEntryLines($this->supplierId, $payment, array_fill_keys($this->lineIds($payment), [$this->centerType => $own]));
        }
        $this->cancel('invoice', $first, $entryId);
        $before = $this->lines($payment);
        $this->assertAllLines([$this->centerType => $own], [$payment]);
        foreach (['221', '311'] as $mask) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $this->centerType, 'account_mask' => $mask, 'enforcement' => 'error']);
        }

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $first,
            [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $different ? $new : $own]], 'document', false);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $first, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, $this->lines($payment));
        self::assertSame([$this->centerType => $own], $this->header('invoice', $second));
    }

    /**
     * Dvě zaúčtované faktury uhrazené jedním bankovním pohybem.
     *
     * @return array{0:list<int>,1:int,2:list<int>} doklady, zápis úhrady, zápisy dokladů
     */
    private function sharedPayment(): array
    {
        $pdo = $this->db->pdo();
        $docs = $entries = [];
        foreach ([1, 2] as $_) {
            $docs[] = $docId = $this->document('invoice', self::YEAR . '-03-10');
            $entries[] = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        }
        $pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count, matched_count)
            VALUES (?, 'shared.gpc', ?, '1000000005', '0100', 'CZK', ?, 1, 0)")->execute([$this->supplierId, sha1(uniqid('', true)), self::YEAR . '-03-12']);
        $pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description, match_status) VALUES (?, ?, 2000, 'CZK', 'Společná úhrada', 'manual')")
            ->execute([(int) $pdo->lastInsertId(), self::YEAR . '-03-12']);
        $tx = (int) $pdo->lastInsertId();
        foreach ($docs as $docId) {
            $pdo->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount, match_type) VALUES (?, ?, ?, 1000, 'manual')")
                ->execute([$this->supplierId, $tx, $docId]);
        }
        $payment = $this->posting->postDocument($this->supplierId, 'bank', $tx, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => 2000.0],
            ['account_code' => '311', 'side' => 'credit', 'amount' => 2000.0],
        ], ['entry_date' => self::YEAR . '-03-12', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        return [$docs, $payment, $entries];
    }

    /** @return array<string,array{0:bool}> */
    public static function requiredPaymentValues(): array
    {
        return ['nepovinná' => [false], 'povinná' => [true]];
    }

    /** Živý doklad z MyÚčta: ruční hodnotu samotné úhrady, kterou akce přepsala, vrácení obnoví i s původem. */
    #[DataProvider('requiredPaymentValues')]
    public function testBulkRestoreReturnsManualValueOfLiveDocumentPayment(bool $required): void
    {
        [$own, $new] = [$this->value($this->centerType, 'LP-1'), $this->value($this->centerType, 'LP-2')];
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $this->dimensions->saveEntryLines($this->supplierId, $payment, array_fill_keys($this->lineIds($payment), [$this->centerType => $own]));
        $before = array_map($this->lines(...), [$entryId, $payment, $correction]);
        if ($required) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $this->centerType, 'account_mask' => '211', 'enforcement' => 'error']);
        }

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$entryId, $payment]);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, array_map($this->lines(...), [$entryId, $payment, $correction]));
    }

    /** Živý doklad z MyÚčta: povinná dimenze, která úhradě i jejímu opravnému zápisu chyběla před akcí, jim po vrácení chybí zase. */
    public function testBulkRestoreEmptiesPaymentOfLiveDocumentDespiteRequiredDimension(): void
    {
        $new = $this->value($this->centerType, 'LK-1');
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '211', 'enforcement' => 'error']);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        $this->assertAllLines([], [$entryId, $payment, $correction]);
    }

    /** @return array<string,array{0:bool}> */
    public static function documentStates(): array
    {
        return ['živý doklad' => [false], 'stornovaný doklad' => [true]];
    }

    /** Snímek akce zná úhradu, ale ne její opravný zápis: ten se vrátí s ní, i když ruční hodnotu úhrady doklad nezná. */
    #[DataProvider('documentStates')]
    public function testBulkRestoreAlignsPaymentCorrectionUnknownToSnapshot(bool $cancelled): void
    {
        [$own, $new, $later] = [$this->value($this->centerType, 'UC-1'), $this->value($this->centerType, 'UC-2'), $this->value($this->projectType, 'UC-P')];
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        if ($cancelled) $this->cancel('invoice', $docId, $entryId);
        $this->dimensions->saveEntryLines($this->supplierId, $payment, array_fill_keys($this->lineIds($payment), [$this->centerType => $own]));
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$payment, $correction]);
        $this->dimensions->saveEntryLines($this->supplierId, $correction, array_fill_keys($this->lineIds($correction), [$this->centerType => $new, $this->projectType => $later]));
        $without = static function (array $rows) use ($correction): array {
            unset($rows[0]['payments'][$correction]);
            return array_values(array_filter($rows, static fn (array $r): bool => ($r['entry_id'] ?? null) !== $correction));
        };

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $without($applied['before']), $applied['fingerprint_after'], $without($applied['after']));

        $this->assertAllLines([$this->centerType => $own], [$payment]);
        $this->assertAllLines([$this->centerType => $own, $this->projectType => $later], [$correction]);
    }

    /** Společnou platbu od akce změnil druhý doklad: po vrácení nese platba i její opravný zápis totéž, jako by akce nebyla. */
    #[DataProvider('documentStates')]
    public function testBulkRestoreRecomputesCorrectionOfSharedPayment(bool $cancelled): void
    {
        [$own, $new] = [$this->value($this->centerType, 'RC-1'), $this->value($this->centerType, 'RC-2')];
        [[$first, $second], $payment, [$entryId]] = $this->sharedPayment();
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $payment]);
        $this->lockUntil(self::YEAR . '-03-31');
        $repost = $this->pairs->repostPair($this->supplierId, $payment, 1, ['debit_account_code' => '221', 'credit_account_code' => '343.100'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);
        $chain = [$payment, (int) $repost['entry_id']];
        if ($cancelled) $this->cancel('invoice', $first, $entryId);
        $state = fn (): array => array_map(fn (int $id): array => array_column($this->lines($id), 'dimensions'), $chain);
        // Platba nese jen středisko společné oběma dokladům.
        foreach ([$first, $second] as $docId) $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $own], null);
        $this->assertAllLines([$this->centerType => $own], $chain);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $second, [$this->centerType => $new], null);
        $expected = $state();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $second, [$this->centerType => $own], null);

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $first, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $second, [$this->centerType => $new], null);
        $this->assertAllLines([$this->centerType => $new], $chain);
        self::assertNotSame($expected, $state());
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $first, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($expected, $state());
    }

    /** Snímek akce z doby, kdy úhrady nenesl. @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private static function withoutPayments(array $rows): array
    {
        unset($rows[0]['payments']);
        return array_values(array_filter($rows, static fn (array $r): bool => empty($r['cascade'])));
    }

    /** Snímek akce z doby, kdy řádky úhrad nenesl: vrácení, které by úhradě vzalo povinnou hodnotu, se odmítne celé. */
    public function testOldSnapshotWithoutPaymentLinesDoesNotRemoveRequiredDimension(): void
    {
        [$own, $new] = [$this->value($this->centerType, 'OP-1'), $this->value($this->centerType, 'OP-2')];
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $chain = [$entryId, $this->cancel('invoice', $docId, $entryId), $payment, $correction];
        $this->dimensions->saveEntryLines($this->supplierId, $payment, array_fill_keys($this->lineIds($payment), [$this->centerType => $own]));
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], $chain);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->centerType, 'account_mask' => '211', 'enforcement' => 'error']);
        $old = self::withoutPayments(...);

        $this->refused('dimension_required', fn () => $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $old($applied['before']), $applied['fingerprint_after'], $old($applied['after'])));

        $this->assertAllLines([$this->centerType => $new], $chain);
        self::assertSame([$this->centerType => $new], $this->header('invoice', $docId));
    }

    /** Stejně starý snímek: povinná dimenze, která úhradě i jejímu opravnému zápisu chybí už před vrácením, vrácení jiného typu nebrání. */
    public function testOldSnapshotWithoutPaymentLinesRestoresOtherTypeDespiteMissingRequiredDimension(): void
    {
        $project = $this->value($this->projectType, 'OM-1');
        [$docId, $entryId, $payment, $correction] = $this->paidWithCorrection();
        $chain = [$entryId, $this->cancel('invoice', $docId, $entryId), $payment, $correction];
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project]], 'document', false);
        $this->assertAllLines([$this->projectType => $project], $chain);
        foreach (['211', '311', '343'] as $mask) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
                ['dimension_type_id' => $this->centerType, 'account_mask' => $mask, 'enforcement' => 'error']);
        }
        $old = self::withoutPayments(...);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $old($applied['before']), $applied['fingerprint_after'], $old($applied['after']));

        $this->assertAllLines([], $chain);
        self::assertSame([], $this->header('invoice', $docId));
    }

    /** Převzatý doklad a snímek z doby, kdy opravný zápis nenesl: opravný zápis se srovná podle řádků, ze kterých vznikl. */
    public function testOldSnapshotOfTakenOverDocumentAlignsCorrection(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'TO-1'), $this->value($this->centerType, 'TO-2')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->db->pdo()->prepare("UPDATE journal_entries SET source_type = 'manual', source_id = NULL WHERE id = ?")->execute([$entryId]);
        (new \MyInvoice\Service\Accounting\DocumentPostingGroup($this->db))->attach($this->supplierId, 'invoice', $docId, [$entryId]);
        foreach ([$entryId, $correctionId] as $id) {
            foreach ($this->lineIds($id) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $old]);
        }
        $correctionLines = $this->lineIds($correctionId);
        $without = static fn (array $snapshot): array => array_values(array_filter($snapshot, static fn (array $r): bool => !in_array($r['line_id'], $correctionLines, true)));
        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new], [$entryId, $correctionId]);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $without($applied['before']), DimensionService::snapshotFingerprint($without($applied['after'])));

        $this->assertAllLines([$this->centerType => $old], [$entryId, $correctionId]);
    }

    /** @return list<int> */
    private function reversalsOf(int $entryId): array
    {
        $id = (int) $this->db->pdo()->query('SELECT COALESCE(reversed_by, 0) FROM journal_entries WHERE id = ' . $entryId)->fetchColumn();
        return $id === 0 ? [] : [$id];
    }

    /** @return array<string,array{0:string}> */
    public static function projectRefusals(): array
    {
        return ['opravný zápis v uzavřeném období' => ['period_not_open'], 'řádek opravného zápisu v alokaci' => ['allocation_source_in_use']];
    }

    /** Změnu zakázky odmítne i opravný zápis: 409 s jeho číslem, ne chyba serveru, a nic se nezmění. */
    #[DataProvider('projectRefusals')]
    public function testProjectReassignmentRefusalNamesLinkedEntry(string $code): void
    {
        [$docId, $entryId, $correctionId] = $this->repostedPair((self::YEAR - 1) . '-12-10', (self::YEAR - 1) . '-12-31', self::YEAR . '-01-05');
        if ($code === 'period_not_open') {
            $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        } else {
            $this->claimLine($docId, $this->lineIds($correctionId)[0]);
        }

        $e = $this->refused($code, fn () => $this->posting->restampProjectDimension($this->supplierId, 'invoice', $docId, $this->projects('Nová')[0]));

        self::assertSame(409, $e->httpStatus);
        self::assertStringEndsWith('Zápis: #' . $correctionId, $e->getMessage());
        self::assertSame([null], array_values(array_unique([...$this->column($entryId, 'project_id'), ...$this->column($correctionId, 'project_id')])));
    }

    /** @return array<string,array{0:bool}> */
    public static function olderProjectCorrections(): array
    {
        return ['starší zápis s ruční výjimkou' => [true], 'aktuální zápis s ručním návratem ke starší zakázce' => [false]];
    }

    #[DataProvider('olderProjectCorrections')]
    public function testProjectReassignmentAlignsOlderProjectOfCorrection(bool $missed): void
    {
        $pdo = $this->db->pdo();
        [$first, $second, $third, $manual] = $this->projects('První', 'Druhá', 'Třetí', 'Ruční');
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE entry_id = ?')->execute([$second, $entryId]);
        if (!$missed) $manual = $first;
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE entry_id = ?')->execute([$missed ? $first : $second, $correctionId]);
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE id = ?')->execute([$manual, $this->lineIds($correctionId)[3]]);
        $pdo->prepare("INSERT INTO activity_log (supplier_id, action, entity_type, entity_id, payload) VALUES (?, 'invoice.project_changed', 'invoice', ?, ?)")
            ->execute([$this->supplierId, $docId, json_encode(['from' => $first, 'to' => $second])]);

        $this->posting->restampProjectDimension($this->supplierId, 'invoice', $docId, $third);

        self::assertSame([$third, $third, $third, $manual], array_map('intval', $this->column($correctionId, 'project_id')));
    }

    public function testProjectReassignmentRefusesUnmatchedCorrectionWithoutPartialChanges(): void
    {
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 400 WHERE entry_id = ? AND pair_no = 2')->execute([$correctionId]);

        $e = $this->refused('pair_correction_mismatch',
            fn () => $this->posting->restampProjectDimension($this->supplierId, 'invoice', $docId, $this->projects('Nová')[0]));

        self::assertSame(409, $e->httpStatus);
        self::assertStringEndsWith('#' . $entryId . ', #' . $correctionId, $e->getMessage());
        foreach ([$entryId, $correctionId] as $id) self::assertSame(array_fill(0, 4, null), $this->column($id, 'project_id'));
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function manualFormerProjects(): array
    {
        return [
            'starší zakázka' => [false, false],
            'ručně bez zakázky' => [true, false],
            'celý opravný zápis vrácen ručně na dřívější zakázku' => [false, true],
        ];
    }

    #[DataProvider('manualFormerProjects')]
    public function testProjectReassignmentKeepsFormerProjectRestoredByHand(bool $empty, bool $all): void
    {
        $pdo = $this->db->pdo();
        [$first, $second, $third] = $this->projects('První', 'Druhá', 'Třetí');
        if ($empty) $first = null;
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $pdo->prepare('UPDATE invoices SET project_id = ? WHERE id = ?')->execute([$first, $docId]);
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE entry_id IN (?, ?)')->execute([$first, $entryId, $correctionId]);
        $action = Bootstrap::buildContainer()->get(\MyInvoice\Action\Invoice\SetInvoiceProjectAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/project')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        $assign = static function (int $project) use ($action, $request, $docId): void {
            $response = $action($request->withParsedBody(['project_id' => $project]), new Psr7Response(), ['id' => (string) $docId]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        };
        $assign($second);
        self::assertSame(array_fill(0, 4, $second), $this->column($correctionId, 'project_id'));
        if ($all) {
            $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE entry_id = ?')->execute([$first, $correctionId]);
        } else {
            $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE id = ?')->execute([$first, $this->lineIds($correctionId)[3]]);
        }
        $reversal = $this->reverse($correctionId);

        $assign($third);

        self::assertSame(array_fill(0, 4, $third), $this->column($entryId, 'project_id'));
        foreach ([$correctionId, $reversal] as $id) {
            self::assertSame($all ? array_fill(0, 4, $first) : [$third, $third, $third, $first], $this->column($id, 'project_id'));
        }
    }

    /** Přijatá faktura přeřazená dvakrát skutečnou akcí: opravný zápis, který první přeřazení minulo, dožene to druhé, i podle stopy bez firmy. */
    #[DataProvider('projectAudits')]
    public function testPurchaseProjectReassignmentReadsAuditOfAction(bool $withSupplier, bool $legacy): void
    {
        $pdo = $this->db->pdo();
        [$first, $second, $third] = $this->projects('První', 'Druhá', 'Třetí');
        $docId = $this->document('purchase_invoice', self::YEAR . '-03-10');
        $pdo->prepare('UPDATE purchase_invoices SET project_id = ? WHERE id = ?')->execute([$first, $docId]);
        $entryId = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $docId, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1000.0], ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.0],
        ], ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1, project_id = ? WHERE supplier_id = ? AND entry_id = ?')->execute([$first, $this->supplierId, $entryId]);
        $this->lockUntil(self::YEAR . '-03-31');
        $repost = $this->pairs->repostPair($this->supplierId, $entryId, 1, ['debit_account_code' => '518', 'credit_account_code' => '343.100'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);
        $correction = (int) $repost['entry_id'];
        $action = Bootstrap::buildContainer()->get(\MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceProjectAction::class);
        $assign = function (int $project) use ($action, $docId): void {
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/project')
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
                ->withParsedBody(['project_id' => $project]);
            self::assertSame(200, $action($request, new Psr7Response(), ['id' => (string) $docId])->getStatusCode());
        };
        $assign($second);
        $audit = $pdo->prepare("SELECT supplier_id FROM activity_log WHERE action = 'purchase_invoice.project_changed' AND entity_id = ?");
        $audit->execute([$docId]);
        self::assertSame($this->supplierId, (int) $audit->fetchColumn());
        if ($legacy) {
            $pdo->prepare("UPDATE activity_log SET supplier_id = ?, payload = JSON_REMOVE(payload, '$.linked_entries_checked')
                WHERE action = 'purchase_invoice.project_changed' AND entity_id = ?")->execute([$withSupplier ? $this->supplierId : null, $docId]);
        }
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE supplier_id = ? AND entry_id = ?')->execute([$first, $this->supplierId, $correction]);

        $assign($third);

        self::assertSame([$third, $third], $this->column($entryId, 'project_id'));
        self::assertSame(array_fill(0, 4, $legacy ? $third : $first), $this->column($correction, 'project_id'));
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function projectAudits(): array
    {
        return ['starší stopa s firmou' => [true, true], 'starší stopa bez firmy' => [false, true], 'ruční změna po kontrole oprav' => [true, false]];
    }

    /** @return array{0:int,1:int,2:int} doklad, zápis se dvěma řádky 602 podle zakázek položek, protizápis */
    private function splitCancelledInvoice(int $p1, int $p2): array
    {
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $this->db->pdo()->prepare("UPDATE invoice_items SET revenue_account_code = '602' WHERE invoice_id = ?")->execute([$docId]);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]]);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, $this->posting->buildFromInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertSame([[], [$this->projectType => $p1], [$this->projectType => $p2]], array_column($this->lines($entryId), 'dimensions'));
        return [$docId, $entryId, $this->cancel('invoice', $docId, $entryId)];
    }

    /** Hromadná akce přidá všem položkám středisko: zakázky, které rozdělené řádky nesou z dokladu, zůstanou. */
    public function testBulkItemChangeKeepsOtherItemTypesOfSplitLines(): void
    {
        [$p1, $p2, $c] = [$this->value($this->projectType, 'BI-1'), $this->value($this->projectType, 'BI-2'), $this->value($this->centerType, 'BI-C')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);

        $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'items', false);

        foreach ([$entryId, $reversalId] as $id) {
            self::assertEquals([$this->projectType => $p1, $this->centerType => $c], $this->lines($id)[1]['dimensions']);
            self::assertEquals([$this->projectType => $p2, $this->centerType => $c], $this->lines($id)[2]['dimensions']);
        }
    }

    /** Řádky rozdělené podle položek převezmou změnu zakázky jedné položky na místě, přeúčtování není potřeba. */
    public function testChangedItemValueMovesItsSplitLine(): void
    {
        [$p1, $p2, $p3] = [$this->value($this->projectType, 'MV-1'), $this->value($this->projectType, 'MV-2'), $this->value($this->projectType, 'MV-3')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);

        foreach ([[$p3, $p2], [$p2, $p3], [null, $p3]] as [$first, $second]) {
            $items = array_map(fn (?int $p): array => $p === null ? [] : [$this->projectType => $p], [1 => $first, 2 => $second]);
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $items);
            foreach ([$entryId, $reversalId] as $id) self::assertSame([[], $items[1], $items[2]], array_column($this->lines($id), 'dimensions'));
        }
    }

    /** Nerozdělený řádek nese hodnotu dokladu, kterou položkám přiřadit nejde: uložení beze změny ji nechá. */
    public function testUnchangedSaveKeepsDocumentValueOfUnsplitLine(): void
    {
        [$p1, $p2] = [$this->value($this->projectType, 'US-1'), $this->value($this->projectType, 'US-2')];
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->projectType => $p1], null);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $items = [2 => [$this->projectType => $p2]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [$this->projectType => $p1], $items);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->projectType => $p1], $items);

        self::assertSame(0, $saved['restamp']['lines']);
        $this->assertAllLines([$this->projectType => $p1], [$entryId, $reversalId]);
    }

    /** @return array<string,array{0:bool}> */
    public static function unsplitValues(): array
    {
        return ['řádek nese vlastní zakázku' => [true], 'řádek zakázku nemá' => [false]];
    }

    /** Pravidlo s výchozí zakázkou nerozhodne o řádku, na kterém se položky v zakázce liší; společné středisko dostane. */
    #[DataProvider('unsplitValues')]
    public function testRuleDefaultDoesNotDecideDivergentTypeOfUnsplitLine(bool $own): void
    {
        [$p1, $p2, $line, $default] = array_map(fn (string $c): int => $this->value($this->projectType, $c), ['RD-1', 'RD-2', 'RD-L', 'RD-D']);
        $center = $this->value($this->centerType, 'RD-C');
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        if ($own) $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->projectType => $line]]);
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $items = [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [], $items);
        (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplierId,
            ['dimension_type_id' => $this->projectType, 'account_mask' => '6', 'enforcement' => 'warning', 'default_value_id' => $default]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $center], $items);

        foreach ([$entryId, $reversalId] as $id) {
            self::assertEquals([$this->centerType => $center] + ($own ? [$this->projectType => $line] : []), $this->lines($id)[1]['dimensions']);
        }
    }

    /** @return array<string,array{0:string,1:array<int,float>}> */
    public static function unifiedItems(): array
    {
        return ['rozsah doklad' => ['document', []], 'rozsah položky' => ['items', []], 'částky řádků neodpovídají položkám' => ['document', [1 => 400.0, 2 => 600.0]]];
    }

    /** Akce sjednotila zakázky položek: vrácení je na řádky páru rozdělí zpátky přesně podle snímku. */
    #[DataProvider('unifiedItems')]
    public function testBulkRestoreSplitsUnifiedItemsBack(string $scope, array $amounts): void
    {
        [$p1, $p2, $x] = [$this->value($this->projectType, 'UF-1'), $this->value($this->projectType, 'UF-2'), $this->value($this->projectType, 'UF-X')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);
        foreach ($amounts as $no => $amount) {
            $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = ? WHERE id IN (?, ?)')->execute([$amount, $this->lineIds($entryId)[$no], $this->lineIds($reversalId)[$no]]);
        }
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $x]], $scope, false);
        self::assertSame([$this->projectType => $x], $this->lines($entryId)[2]['dimensions']);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    /** Totéž ručně uložením dokladu: řádky položek se stejnou zakázkou rozliší částka. */
    public function testUnifiedItemsCanBeSeparatedByAmount(): void
    {
        [$p1, $p2, $x] = [$this->value($this->projectType, 'SA-1'), $this->value($this->projectType, 'SA-2'), $this->value($this->projectType, 'SA-X')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);
        foreach ([[$x, $x], [$p1, $p2]] as [$first, $second]) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $first], 2 => [$this->projectType => $second]]);
            foreach ([$entryId, $reversalId] as $id) {
                self::assertSame([[], [$this->projectType => $first], [$this->projectType => $second]], array_column($this->lines($id), 'dimensions'));
            }
        }
    }

    /** Faktura v cizí měně: částka položky se s řádkem v korunách porovná kurzem dokladu. */
    public function testUnifiedItemsOfForeignInvoiceCanBeSeparatedByAmount(): void
    {
        [$p1, $p2, $x] = [$this->value($this->projectType, 'SF-1'), $this->value($this->projectType, 'SF-2'), $this->value($this->projectType, 'SF-X')];
        $pdo = $this->db->pdo();
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $pdo->prepare("UPDATE invoices SET currency_id = (SELECT MIN(id) FROM currencies WHERE code = 'EUR'), exchange_rate = 25,
                total_without_vat = 40, total_with_vat = 40 WHERE id = ?")->execute([$docId]);
        foreach ([10, 30] as $no => $amount) {
            $pdo->prepare("UPDATE invoice_items SET revenue_account_code = '602', unit_price_without_vat = ?, total_without_vat = ?, total_with_vat = ?
                WHERE invoice_id = ? AND order_index = ?")->execute([$amount, $amount, $amount, $docId, $no]);
        }
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]]);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, $this->posting->buildFromInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertSame([1000.0, 250.0, 750.0], array_map('floatval', $pdo->query("SELECT amount FROM journal_entry_lines WHERE entry_id = {$entryId} ORDER BY line_no, id")->fetchAll(PDO::FETCH_COLUMN)));
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        foreach ([[$x, $x], [$p2, $p1]] as [$first, $second]) {
            $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $first], 2 => [$this->projectType => $second]]);
            foreach ([$entryId, $reversalId] as $id) {
                self::assertSame([[], [$this->projectType => $first], [$this->projectType => $second]], array_column($this->lines($id), 'dimensions'));
            }
        }
    }

    /** Živá faktura: opravný zápis řádku druhé položky má ručně změněnou částku, změně první položky nebrání. */
    public function testMismatchedCorrectionOfOtherItemDoesNotBlockLiveDocument(): void
    {
        [$p1, $p2, $p3] = [$this->value($this->projectType, 'LV-1'), $this->value($this->projectType, 'LV-2'), $this->value($this->projectType, 'LV-3')];
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $this->db->pdo()->prepare("UPDATE invoice_items SET revenue_account_code = '602' WHERE invoice_id = ?")->execute([$docId]);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500.0], ['account_code' => '602', 'side' => 'credit', 'amount' => 500.0],
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500.0], ['account_code' => '602', 'side' => 'credit', 'amount' => 500.0],
        ], ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]]);
        // Dvě dvojice 311/602, každá s dimenzemi své položky.
        $pdo = $this->db->pdo();
        $ids = $this->lineIds($entryId);
        self::assertCount(4, $ids);
        $credits = $pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$entryId} AND side = 'credit' ORDER BY line_no, id")->fetchAll(PDO::FETCH_COLUMN);
        $debits = array_values(array_diff($ids, array_map('intval', $credits)));
        foreach ($credits as $i => $line) {
            $pdo->prepare('UPDATE journal_entry_lines SET pair_no = ? WHERE id IN (?, ?)')->execute([$i + 1, $line, $debits[$i]]);
            $this->assignments->replaceLineDimensions($this->supplierId, (int) $line, [$this->projectType => [$p1, $p2][$i]],
                [$this->projectType => ['origin' => 'explicit', 'ref' => 'document:invoice:' . $docId . ':' . ($i + 1)]]);
        }
        $correctionId = $this->repost($entryId, 2, '343', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->lockUntil(null);
        $before = $this->lines($correctionId);
        self::assertContains([$this->projectType => $p2], array_column($before, 'dimensions'));
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = amount + 1 WHERE entry_id = ?')->execute([$correctionId]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p3], 2 => [$this->projectType => $p2]]);

        self::assertSame($before, $this->lines($correctionId));
    }

    /** Ručně upravené storno u dvou položek: po srovnání řádku změněné položky v deníku doklad uložit jde. */
    public function testEditedReversalOfTwoItemsAcceptsAlignedChangeOfOne(): void
    {
        [$p1, $p2, $p3] = [$this->value($this->projectType, 'TI-1'), $this->value($this->projectType, 'TI-2'), $this->value($this->projectType, 'TI-3')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = amount - 1 WHERE entry_id = ?')->execute([$reversalId]);
        foreach ([$entryId, $reversalId] as $id) $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[1] => [$this->projectType => $p3]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p3], 2 => [$this->projectType => $p2]]);

        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], [$this->projectType => $p3], [$this->projectType => $p2]], array_column($this->lines($id), 'dimensions'));
    }

    /** Položka dosud bez zakázky, na zápisu ji má řádek už ručně: protizápis ji převezme, i když jinou má druhá položka. */
    public function testValueAddedToEmptyItemReachesReversal(): void
    {
        [$p1, $p2] = [$this->value($this->projectType, 'EI-1'), $this->value($this->projectType, 'EI-2')];
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $this->db->pdo()->prepare("UPDATE invoice_items SET revenue_account_code = '602' WHERE invoice_id = ?")->execute([$docId]);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [2 => [$this->projectType => $p2]]);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, $this->posting->buildFromInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertSame([[], [], [$this->projectType => $p2]], array_column($this->lines($entryId), 'dimensions'));
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->projectType => $p1]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p1], 2 => [$this->projectType => $p2]]);

        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], [$this->projectType => $p1], [$this->projectType => $p2]], array_column($this->lines($id), 'dimensions'));
    }

    /** Řádek první položky někdo ručně přesunul na zakázku druhé: její nová hodnota nesmí tiše zmizet, uložení se odmítne. */
    public function testChangeOfItemWithoutItsLineIsRefused(): void
    {
        [$p1, $p2, $p3] = [$this->value($this->projectType, 'NL-1'), $this->value($this->projectType, 'NL-2'), $this->value($this->projectType, 'NL-3')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->projectType => $p2]]);
        $before = [$this->lines($entryId), $this->lines($reversalId)];

        $e = $this->refused('cancelled_document_repost', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [],
            [1 => [$this->projectType => $p3], 2 => [$this->projectType => $p2]]));

        self::assertStringContainsString('#' . $entryId, $e->getMessage());
        self::assertSame($before, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    /** @return array<string,array{0:bool}> */
    public static function changedTypes(): array
    {
        return ['jiný typ' => [false], 'stejný typ' => [true]];
    }

    /** Nerozdělený řádek jiného účtu změně první položky nebrání, ani když se mění typ, ve kterém se jeho položky liší. */
    #[DataProvider('changedTypes')]
    public function testUnsplitLineOfOtherAccountDoesNotBlockItemChange(bool $sameType): void
    {
        $type = $sameType ? $this->projectType : $this->centerType;
        $center = $this->value($type, 'OA-C');
        $docId = $this->document('invoice', self::YEAR . '-03-10', 3);
        foreach (['602', '604', '604'] as $i => $account) {
            $this->db->pdo()->prepare('UPDATE invoice_items SET revenue_account_code = ? WHERE invoice_id = ? AND order_index = ?')->execute([$account, $docId, $i]);
        }
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 333.33],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 666.67],
        ], ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertCount(3, $this->lines($entryId));
        $items = [2 => [$this->projectType => $this->value($this->projectType, 'OA-2')], 3 => [$this->projectType => $this->value($this->projectType, 'OA-3')]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [], $items);
        $reversalId = $this->cancel('invoice', $docId, $entryId);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$type => $center]] + $items);

        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], [$type => $center], []], array_column($this->lines($id), 'dimensions'));
    }

    /**
     * Faktura se třemi položkami na 602 (100, 300, 600 Kč), každá se svým řádkem, pak storno.
     *
     * @param list<int> $projects
     * @return array{0:int,1:int,2:int}
     */
    private function threeItems(array $projects): array
    {
        $pdo = $this->db->pdo();
        $docId = $this->document('invoice', self::YEAR . '-03-10', 3);
        foreach ([100, 300, 600] as $i => $amount) {
            $pdo->prepare("UPDATE invoice_items SET revenue_account_code = '602', unit_price_without_vat = ?, total_without_vat = ?, total_with_vat = ? WHERE invoice_id = ? AND order_index = ?")
                ->execute([$amount, $amount, $amount, $docId, $i]);
        }
        // Každá položka má při zaúčtování vlastní zakázku, aby měla i vlastní řádek.
        $own = array_map(fn (int $no): array => [$this->projectType => $this->value($this->projectType, 'T3-' . $no)], [1 => 1, 2 => 2, 3 => 3]);
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $own);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, $this->posting->buildFromInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        self::assertCount(4, $this->lines($entryId));
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $docId, [], $this->projectItems($projects));
        foreach ($projects as $i => $project) {
            $this->assignments->replaceLineDimensions($this->supplierId, $this->lineIds($entryId)[$i + 1], [$this->projectType => $project],
                [$this->projectType => ['origin' => 'explicit', 'ref' => 'document:invoice:' . $docId . ':' . ($i + 1)]]);
        }
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], ...array_values($this->projectItems($projects))], array_column($this->lines($id), 'dimensions'));
        return [$docId, $entryId, $reversalId];
    }

    /** @param list<int> $projects @return array<int,array<int,int>> */
    private function projectItems(array $projects): array
    {
        return array_combine(range(1, count($projects)), array_map(fn (int $id): array => [$this->projectType => $id], $projects));
    }

    /** @return array<string,array{0:list<string>,1:string,2:list<string>}> */
    public static function lostItemLines(): array
    {
        return [
            'nová hodnota patří i jiné položce' => [['A', 'B', 'C'], 'C', ['B', 'B', 'C']],
            'stejnou změnu má i jiná položka' => [['A', 'B', 'A'], 'B', ['N', 'B', 'N']],
        ];
    }

    /** Řádek první položky leží v deníku ručně jinde a její změna se na žádný řádek nedostane: uložení se odmítne. */
    #[DataProvider('lostItemLines')]
    public function testLostLineOfChangedItemIsRefused(array $before, string $moved, array $after): void
    {
        $id = array_map(fn (string $code): int => $this->value($this->projectType, 'LL-' . $code), ['A' => 'A', 'B' => 'B', 'C' => 'C', 'N' => 'N']);
        [$docId, $entryId, $reversalId] = $this->threeItems(array_map(static fn (string $c): int => $id[$c], $before));
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, [$this->lineIds($entryId)[1] => [$this->projectType => $id[$moved]]]);
        $state = [$this->lines($entryId), $this->lines($reversalId)];

        $this->refused('cancelled_document_repost', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [],
            $this->projectItems(array_map(static fn (string $c): int => $id[$c], $after))));

        self::assertSame($state, [$this->lines($entryId), $this->lines($reversalId)]);
    }

    /** Řádek první položky srovnaný v deníku na zakázku, kterou má i druhá: doklad se s tím uložit dá. */
    public function testChangeAlignedToValueOfOtherItemIsAccepted(): void
    {
        [$a, $b, $c] = [$this->value($this->projectType, 'AV-A'), $this->value($this->projectType, 'AV-B'), $this->value($this->projectType, 'AV-C')];
        [$docId, $entryId, $reversalId] = $this->threeItems([$a, $b, $c]);
        foreach ([$entryId, $reversalId] as $id) $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[1] => [$this->projectType => $b]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $this->projectItems([$b, $b, $c]));

        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], ...array_values($this->projectItems([$b, $b, $c]))], array_column($this->lines($id), 'dimensions'));
    }

    /** Ruční zakázka na řádku první položky změně třetí položky nebrání a zůstane. */
    #[DataProvider('manualLineValues')]
    public function testManualLineOfUnchangedItemDoesNotBlockOtherItem(string $manual): void
    {
        [$a, $b, $c, $n] = [$this->value($this->projectType, 'MU-A'), $this->value($this->projectType, 'MU-B'), $this->value($this->projectType, 'MU-C'), $this->value($this->projectType, 'MU-N')];
        $hand = $manual === 'B' ? $b : $this->value($this->projectType, 'MU-X');
        [$docId, $entryId, $reversalId] = $this->threeItems([$a, $b, $c]);
        foreach ([$entryId, $reversalId] as $id) $this->dimensions->saveEntryLines($this->supplierId, $id, [$this->lineIds($id)[1] => [$this->projectType => $hand]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], $this->projectItems([$a, $b, $n]));

        foreach ([$entryId, $reversalId] as $id) self::assertSame([[], ...array_values($this->projectItems([$hand, $b, $n]))], array_column($this->lines($id), 'dimensions'));
    }

    /** @return array<string,array{0:string}> */
    public static function manualLineValues(): array
    {
        return ['zakázka jiné položky' => ['B'], 'zakázka, kterou doklad nemá' => ['X']];
    }

    /** Neplátce účtuje náklad s daní: sjednocené položky rozliší částka řádku, ne základ bez daně. */
    public function testUnifiedPurchaseItemsAreSeparatedByBookedCost(): void
    {
        $pdo = $this->db->pdo();
        [$p1, $p2, $x] = [$this->value($this->projectType, 'PC-1'), $this->value($this->projectType, 'PC-2'), $this->value($this->projectType, 'PC-X')];
        $docId = $this->document('purchase_invoice', self::YEAR . '-03-10');
        $pdo->prepare('UPDATE purchase_invoices SET total_without_vat = 300, total_vat = 63, total_with_vat = 363 WHERE id = ?')->execute([$docId]);
        $pdo->prepare('UPDATE purchase_invoice_items SET unit_price_without_vat = 100, vat_rate_snapshot = 21, total_without_vat = 100, total_vat = 21, total_with_vat = 121 WHERE purchase_invoice_id = ?')->execute([$docId]);
        $pdo->prepare('INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code)
            VALUES (?, "Služba", 1, "ks", 200, ?, 21, 200, 42, 242, 1, "40")')->execute([$docId, $this->vatRateId]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docId, [], $this->projectItems([$p1, $p2]));
        $entryId = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $docId, $this->posting->buildFromPurchaseInvoice($this->supplierId, $docId),
            ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $costs = array_map('intval', $pdo->query("SELECT l.id FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id WHERE l.entry_id = {$entryId} AND a.account_type = 'expense' ORDER BY l.amount")->fetchAll(PDO::FETCH_COLUMN));
        self::assertCount(2, $costs);
        self::assertSame([121.0, 242.0], array_map(static fn (int $id): float => (float) $pdo->query('SELECT amount FROM journal_entry_lines WHERE id = ' . $id)->fetchColumn(), $costs));
        $before = $this->lines($entryId);
        $reversalId = $this->cancel('purchase_invoice', $docId, $entryId);

        foreach ([[$x, $x], [$p1, $p2]] as $projects) {
            $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docId, [], $this->projectItems($projects));
            $dims = $this->assignments->lineDimensions($this->supplierId, $costs);
            self::assertSame($projects, [$dims[$costs[0]][$this->projectType], $dims[$costs[1]][$this->projectType]]);
        }
        self::assertSame($before, $this->lines($entryId));
        self::assertSame($before, $this->lines($reversalId));
    }

    /** Změna jen na položce se úhrady dokladu ani jejího opravného zápisu netýká. */
    public function testItemChangeLeavesPaymentCorrectionAlone(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'IC-1'), $this->value($this->centerType, 'IC-2')];
        [$docId, , $payment, $correction] = $this->paidWithCorrection();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $before = [$this->lines($payment), $this->lines($correction)];

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], [1 => [$this->centerType => $new]]);

        self::assertSame($before, [$this->lines($payment), $this->lines($correction)]);
    }

    /** Karta majetku z položky dosud bez zakázky, na jejím zápisu ručně: opravný zápis ji převezme, i když jinou má druhá položka. */
    public function testValueAddedToAssetItemReachesCorrection(): void
    {
        $pdo = $this->db->pdo();
        [$p1, $p2] = [$this->value($this->projectType, 'AI-1'), $this->value($this->projectType, 'AI-2')];
        $docId = $this->document('purchase_invoice', self::YEAR . '-03-10');
        $itemId = (int) $pdo->query('SELECT id FROM purchase_invoice_items WHERE purchase_invoice_id = ' . $docId)->fetchColumn();
        $pdo->prepare('INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code)
            VALUES (?, "Služba", 1, "ks", 200, ?, 0, 200, 0, 200, 1, "40")')->execute([$docId, $this->vatRateId]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docId, [], [2 => [$this->projectType => $p2]]);
        $pdo->prepare("INSERT INTO assets (supplier_id, inventory_number, name, input_price, acquisition_date, put_into_use_date, status, asset_account_code, accumulated_account_code, purchase_invoice_id, purchase_invoice_item_id)
            VALUES (?, 'SYN-1', 'Stroj', 1000, ?, ?, 'in_use', '022', '082', ?, ?)")->execute([$this->supplierId, self::YEAR . '-03-10', self::YEAR . '-03-10', $docId, $itemId]);
        $assetId = (int) $pdo->lastInsertId();
        $entryId = $this->posting->postDocument($this->supplierId, 'asset', $assetId, [
            ['account_code' => '501', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.0],
        ], ['entry_date' => self::YEAR . '-03-10', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE entry_id = ?')->execute([$entryId]);
        $this->lockUntil(self::YEAR . '-03-31');
        $repost = $this->pairs->repostPair($this->supplierId, $entryId, 1, ['debit_account_code' => '501', 'credit_account_code' => '343.100'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $correction = (int) $repost['entry_id'];
        $this->lockUntil(null);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), [$this->projectType => $p1]));
        $this->assertAllLines([], [$correction]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docId, [], $this->projectItems([$p1, $p2]));

        $this->assertAllLines([$this->projectType => $p1], [$entryId, $correction]);
    }

    /** Stejný rozpad obou položek je společná hodnota jejich řádku. */
    public function testEqualSplitsOfItemsReachUnsplitLine(): void
    {
        [$a, $b] = [$this->value($this->projectType, 'ES-1'), $this->value($this->projectType, 'ES-2')];
        $docId = $this->document('invoice', self::YEAR . '-03-10', 2);
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $reversalId = $this->cancel('invoice', $docId, $entryId);
        $split = [$this->projectType => [['value_id' => $a, 'share' => 0.6], ['value_id' => $b, 'share' => 0.4]]];

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [], false, [1 => $split, 2 => $split]);

        foreach ([$entryId, $reversalId] as $id) self::assertEqualsWithDelta([$a => 0.6, $b => 0.4], $this->lines($id)[1]['splits'][$this->projectType] ?? [], 0.0001);
    }

    /** Ručně upravené storno a nová hodnota ručně jen na zápisu: protizápis by zůstal se starou, uložení se odmítne. */
    public function testEditedReversalWithOldValueIsRefusedWhenOnlyEntryWasAligned(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'HR-1'), $this->value($this->centerType, 'HR-2')];
        [$docId, $entryId, $reversalId] = $this->cancelled('invoice', self::YEAR . '-03-10');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = 900 WHERE entry_id = ?')->execute([$reversalId]);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), [$this->centerType => $new]));

        $e = $this->refused('cancelled_pair_mismatch', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $new], null));

        self::assertStringContainsString('#' . $reversalId, $e->getMessage());
        self::assertSame([$this->centerType => $old], $this->header('invoice', $docId));
    }

    /** Totéž u opravného zápisu dvojice. */
    public function testEditedCorrectionWithOldValueIsRefusedWhenOnlyEntryWasAligned(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'HC-1'), $this->value($this->centerType, 'HC-2')];
        [$docId, $entryId, $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET amount = amount + 1 WHERE entry_id = ?')->execute([$correctionId]);
        $this->dimensions->saveEntryLines($this->supplierId, $entryId, array_fill_keys($this->lineIds($entryId), [$this->centerType => $new]));
        $save = fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $new], null);

        $this->refused('pair_correction_mismatch', $save);
        $this->dimensions->saveEntryLines($this->supplierId, $correctionId, array_fill_keys($this->lineIds($correctionId), [$this->centerType => $new]));
        $save();

        $this->assertAllLines([$this->centerType => $new], [$entryId, $correctionId]);
    }

    /** Ruční hodnota protizápisu shodná s dřívější zakázkou jiné položky není hodnota dokladu a zůstane. */
    public function testManualValueEqualToOtherItemStaysOnReversal(): void
    {
        [$p1, $p2, $p3] = [$this->value($this->projectType, 'OI-1'), $this->value($this->projectType, 'OI-2'), $this->value($this->projectType, 'OI-3')];
        [$docId, $entryId, $reversalId] = $this->splitCancelledInvoice($p1, $p2);
        $this->dimensions->saveEntryLines($this->supplierId, $reversalId, [$this->lineIds($reversalId)[2] => [$this->projectType => $p1]]);

        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [], [1 => [$this->projectType => $p3], 2 => [$this->projectType => $p2]]);

        self::assertSame([[], [$this->projectType => $p3], [$this->projectType => $p2]], array_column($this->lines($entryId), 'dimensions'));
        self::assertSame([[], [$this->projectType => $p3], [$this->projectType => $p1]], array_column($this->lines($reversalId), 'dimensions'));
    }

    /** Uložení stornovaného dokladu odmítne řádek úhrady v alokaci: hláška jmenuje zápis úhrady, ne stornovaný pár. */
    public function testRefusalByPaymentNamesPaymentEntry(): void
    {
        [$docId, $entryId, $payment] = $this->paidWithCorrection();
        $this->cancel('invoice', $docId, $entryId);
        $this->claimLine($docId, $this->lineIds($payment)[0]);

        $e = $this->refused('allocation_source_in_use', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId,
            [$this->centerType => $this->value($this->centerType, 'PAYN')], null));

        self::assertStringEndsWith('Zápis: #' . $payment, $e->getMessage());
    }

    /** Totéž u stornovaného dokladu bez vlastního zápisu: hláška zápis úhrady jmenuje také. */
    public function testRefusalByPaymentOfUnpostedDocumentNamesPaymentEntry(): void
    {
        [$docId, $entryId, $payment] = $this->paidWithCorrection();
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE journal_entries SET source_type = "manual", source_id = NULL WHERE id = ?')->execute([$entryId]);
        $pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$docId]);
        $this->claimLine($docId, $this->lineIds($payment)[0]);

        $e = $this->refused('allocation_source_in_use', fn () => $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId,
            [$this->centerType => $this->value($this->centerType, 'PAYU')], null));

        self::assertStringEndsWith('Zápis: #' . $payment, $e->getMessage());
    }

    /** Pokladní doklad: dosavadní zakázka se čte z něj, ne z faktury se stejným id. */
    public function testCashProjectReassignmentReadsItsOwnFormerProject(): void
    {
        $pdo = $this->db->pdo();
        [$old, $new] = $this->projects('Původní', 'Nová');
        [, , $payment, $correction] = $this->paidWithCorrection();
        $cashId = (int) $pdo->query('SELECT source_id FROM journal_entries WHERE id = ' . $payment)->fetchColumn();
        $pdo->prepare('UPDATE cash_documents SET project_id = ? WHERE id = ?')->execute([$old, $cashId]);
        $pdo->prepare('UPDATE journal_entry_lines SET project_id = ? WHERE entry_id IN (?, ?)')->execute([$old, $payment, $correction]);

        $this->posting->restampProjectDimension($this->supplierId, 'cash', $cashId, $new);

        foreach ([$payment, $correction] as $id) self::assertSame([$new], array_values(array_unique(array_map('intval', $this->column($id, 'project_id')))));
    }

    /** Akce změnila středisko, zakázku měl opravný zápis ručně už dřív: vrácení obnoví středisko a zakázku nechá. */
    public function testBulkRestoreReturnsChangedTypeNextToManualOne(): void
    {
        [$old, $new, $project] = [$this->value($this->centerType, 'NM-1'), $this->value($this->centerType, 'NM-2'), $this->value($this->projectType, 'NM-P')];
        [$docId, , , $correction] = $this->paidWithCorrection();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->dimensions->saveEntryLines($this->supplierId, $correction, array_fill_keys($this->lineIds($correction), [$this->centerType => $old, $this->projectType => $project]));
        $before = $this->lines($correction);

        $applied = $this->dimensions->bulkPatchDocument($this->supplierId, 'invoice', $docId, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->assertAllLines([$this->centerType => $new, $this->projectType => $project], [$correction]);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'invoice', $docId, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        self::assertSame($before, $this->lines($correction));
    }

    /** Zastaralý je jen opravný zápis úhrady: hromadná akce se stejnou hodnotou ho nabídne ke změně a dorovná. */
    public function testBulkOfferAlignsStalePaymentCorrection(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'AL-1'), $this->value($this->centerType, 'AL-2')];
        [$docId, , , $correction] = $this->paidWithCorrection();
        $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $new], null);
        $this->stale([$correction], $old, $docId);

        $dry = $this->bulkJob(['kind' => 'dry_run', 'ids' => [$docId], 'dimensions' => [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]]]);
        self::assertSame(['would_change'], $this->bulkStatuses($dry));
        self::assertSame(['applied'], $this->bulkStatuses($this->bulkJob(['kind' => 'apply', 'dry_run_job_id' => $dry, 'ids' => [$docId]])));

        $this->assertAllLines([$this->centerType => $new], [$correction]);
    }

    /** Jeden bankovní pohyb hradí dvě faktury: akce na obou a její vrácení obnoví opravný zápis úhrady přesně. */
    public function testBulkRollbackOfSharedPaymentRestoresCorrection(): void
    {
        [$old, $new, $manual] = [$this->value($this->centerType, 'SH-1'), $this->value($this->centerType, 'SH-2'), $this->value($this->centerType, 'SH-3')];
        $pdo = $this->db->pdo();
        [$docs, $payment] = $this->sharedPayment();
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $payment]);
        $this->lockUntil(self::YEAR . '-03-31');
        $correction = (int) $this->pairs->repostPair($this->supplierId, $payment, 1, ['debit_account_code' => '221', 'credit_account_code' => '343.100'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId])['entry_id'];
        $this->lockUntil(null);
        foreach ($docs as $docId) $this->dimensions->saveDocument($this->supplierId, 'invoice', $docId, [$this->centerType => $old], null);
        $this->assertAllLines([$this->centerType => $old], [$payment, $correction]);
        $this->dimensions->saveEntryLines($this->supplierId, $correction, [$this->lineIds($correction)[0] => [$this->centerType => $manual]]);
        $state = fn (): array => array_map(static fn (array $l): array => [$l['dimensions'], $l['splits']], [...$this->lines($payment), ...$this->lines($correction)]);
        $before = $state();

        $dry = $this->bulkJob(['kind' => 'dry_run', 'ids' => $docs, 'dimensions' => [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]]]);
        $apply = $this->bulkJob(['kind' => 'apply', 'dry_run_job_id' => $dry, 'ids' => $docs, 'dimensions' => [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]]]);
        self::assertSame(['applied', 'applied'], $this->bulkStatuses($apply));
        $this->assertAllLines([$this->centerType => $new], [$payment, $correction]);
        self::assertSame(['applied', 'applied'], $this->bulkStatuses($this->bulkJob(['kind' => 'rollback', 'rollback_of_job_id' => $apply, 'ids' => $docs])));

        self::assertSame($before, $state());
    }

    /** Akce zakázky dokladu: 409 s číslem opravného zápisu a zakázka dokladu se nezmění. */
    public function testProjectActionReturnsEntryNumberAndKeepsDocument(): void
    {
        [$docId, , $correctionId] = $this->repostedPair(self::YEAR . '-03-10', self::YEAR . '-03-31', self::YEAR . '-04-02');
        $this->claimLine($docId, $this->lineIds($correctionId)[0]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/project')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withParsedBody(['project_id' => $this->projects('Akce')[0]]);

        $action = Bootstrap::buildContainer()->get(\MyInvoice\Action\Invoice\SetInvoiceProjectAction::class);
        $response = $action($request, new Psr7Response(), ['id' => (string) $docId]);

        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        $error = json_decode((string) $response->getBody(), true)['error'];
        self::assertSame('allocation_source_in_use', $error['code']);
        self::assertStringEndsWith('#' . $correctionId, $error['message']);
        self::assertNull($this->db->pdo()->query('SELECT project_id FROM invoices WHERE id = ' . $docId)->fetchColumn());
    }

    // ── pomocné ──────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $params */
    private function bulkJob(array $params): int
    {
        $container = Bootstrap::buildContainer();
        $jobs = $container->get(\MyInvoice\Repository\ImportJobRepository::class);
        $jobId = $jobs->create($this->supplierId, \MyInvoice\Service\Accounting\Bulk\BulkActionService::SOURCE,
            $params + ['operation' => 'set_dimensions', 'target' => 'invoice', 'scope' => 'document', 'selection_count' => count($params['ids'])], $this->userId);
        $container->get(\MyInvoice\Service\Accounting\Bulk\BulkActionService::class)->run($jobId);
        $job = $jobs->find($jobId, $this->supplierId);
        self::assertContains($job['status'], ['completed', 'completed_with_warnings'], (string) $job['last_error']);
        return $jobId;
    }

    /** @return list<string> */
    private function bulkStatuses(int $jobId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM accounting_bulk_items WHERE supplier_id = ? AND job_id = ? ORDER BY id');
        $stmt->execute([$this->supplierId, $jobId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<int> */
    private function projects(string ...$names): array
    {
        $pdo = $this->db->pdo();
        $out = [];
        foreach ($names as $name) {
            $pdo->prepare('INSERT INTO projects (client_id, name, currency_id) VALUES (?, ?, ?)')->execute([$this->clientId, $name, $this->currencyId]);
            $out[] = (int) $pdo->lastInsertId();
        }
        return $out;
    }

    /**
     * Faktura uhrazená v pokladně, dvojice úhrady přeúčtovaná opravným zápisem na 343.100.
     *
     * @return array{0:int,1:int,2:int,3:int} doklad, zápis, zápis úhrady, opravný zápis úhrady
     */
    private function paidWithCorrection(): array
    {
        $pdo = $this->db->pdo();
        $docId = $this->document('invoice', self::YEAR . '-03-10');
        $entryId = $this->postFor('invoice', $docId, self::YEAR . '-03-10');
        $cashId = $this->document('cash_document', self::YEAR . '-03-12');
        $pdo->prepare("UPDATE cash_documents SET doc_type = 'in', invoice_id = ? WHERE id = ?")->execute([$docId, $cashId]);
        $payment = $this->posting->postDocument($this->supplierId, 'cash', $cashId, [
            ['account_code' => '211', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '311', 'side' => 'credit', 'amount' => 1000.0],
        ], ['entry_date' => self::YEAR . '-03-12', 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $payment]);
        $this->lockUntil(self::YEAR . '-03-31');
        $repost = $this->pairs->repostPair($this->supplierId, $payment, 1, ['debit_account_code' => '211', 'credit_account_code' => '343.100'],
            ['entry_date' => self::YEAR . '-04-02', 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);
        return [$docId, $entryId, $payment, (int) $repost['entry_id']];
    }

    /** Řádky zápisů se starší hodnotou střediska z dokladu. @param list<int> $entryIds */
    private function stale(array $entryIds, int $center, int $docId): void
    {
        foreach ($entryIds as $entryId) {
            foreach ($this->lineIds($entryId) as $line) {
                $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $center],
                    [$this->centerType => ['origin' => 'explicit', 'ref' => 'document:invoice:' . $docId . ':0']]);
            }
        }
    }

    /** @param list<array<string,mixed>> $snapshot @return list<int> */
    private static function snapshotLineIds(array $snapshot): array
    {
        return array_values(array_map('intval', array_filter(array_column($snapshot, 'line_id'))));
    }

    /** Řádek deníku jako zdroj aktivní společné alokace. */
    private function claimLine(int $docId, int $lineId): void
    {
        $pdo = $this->db->pdo();
        $hash = hash('sha256', 'claim-' . $docId);
        $pdo->prepare('INSERT INTO joint_allocation_keys (supplier_id,code,name) VALUES (?,?,?)')->execute([$this->supplierId, 'KEY-' . $docId, 'Syntetický klíč']);
        $key = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO joint_allocation_key_versions (supplier_id,key_id,version_no,valid_from,valid_to,basis,explanation,rounding_policy,cells_json,content_hash)
            VALUES (?,?,1,?,?,'fixed','Syntetický doklad','half_up_largest_weight_v1','[]',?)")
            ->execute([$this->supplierId, $key, self::YEAR . '-01-01', (self::YEAR + 1) . '-01-01', $hash]);
        $version = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO joint_allocation_batches (supplier_id,key_version_id,target_date,reason,idempotency_key,request_hash,preview_hash,snapshot_json)
            VALUES (?,?,?,'Syntetická alokace',?,?,?,'{}')")
            ->execute([$this->supplierId, $version, self::YEAR . '-06-30', 'batch-' . $docId, $hash, $hash]);
        $batch = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO joint_allocation_source_claims (supplier_id,line_id,batch_id) VALUES (?,?,?)')
            ->execute([$this->supplierId, $lineId, $batch]);
    }

    /** @return list<int> opravné zápisy, které přímo navazují na dvojice zápisu */
    private function correctionsOf(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT DISTINCT reversal_entry_id FROM journal_pair_reversals WHERE supplier_id = ? AND entry_id = ? ORDER BY 1');
        $stmt->execute([$this->supplierId, $entryId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Přeúčtuje dvojici opravným zápisem (datum zápisu je při přeúčtování zamčené). @return int opravný zápis */
    private function repost(int $entryId, int $pairNo, string $credit, string $lockedUntil, string $date): int
    {
        $this->lockUntil($lockedUntil);
        $repost = $this->pairs->repostPair($this->supplierId, $entryId, $pairNo, ['debit_account_code' => '311', 'credit_account_code' => $credit],
            ['entry_date' => $date, 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);
        return (int) $repost['entry_id'];
    }

    /** @param list<int> $entryIds @param array<int,int> $dimensions */
    private function assertAllLines(array $dimensions, array $entryIds): void
    {
        foreach ($entryIds as $entryId) {
            foreach ($this->lines($entryId) as $no => $line) {
                self::assertSame($dimensions, $line['dimensions'], 'Zápis #' . $entryId . ', řádek ' . $no);
            }
        }
    }

    /**
     * Faktura se dvěma dvojicemi (311/602, 311/604), druhá přeúčtovaná na 343.100 opravným zápisem
     * (datum zápisu v uzamčeném období).
     *
     * @return array{0:int,1:int,2:int} doklad, zápis, opravný zápis
     */
    private function repostedPair(string $date, string $lockedUntil, string $correctionDate, bool $redStorno = false): array
    {
        $docId = $this->document('invoice', $date, 2);
        $entryId = $this->posting->postDocument($this->supplierId, 'invoice', $docId, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500.0],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 500.0],
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500.0],
            ['account_code' => '604', 'side' => 'credit', 'amount' => 500.0],
        ], ['entry_date' => $date, 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = FLOOR(line_no / 2) + 1 WHERE supplier_id = ? AND entry_id = ?')
            ->execute([$this->supplierId, $entryId]);
        if ($redStorno) {
            // Oba řádky přeúčtované dvojice jako červené storno.
            $this->db->pdo()->prepare("UPDATE journal_entry_lines SET is_red_storno = 1 WHERE supplier_id = ? AND entry_id = ? AND pair_no = 2")
                ->execute([$this->supplierId, $entryId]);
        }
        $this->lockUntil($lockedUntil);
        $repost = $this->pairs->repostPair($this->supplierId, $entryId, 2, ['debit_account_code' => '311', 'credit_account_code' => '343.100'],
            ['entry_date' => $correctionDate, 'user_id' => $this->userId]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->lockUntil(null);
        return [$docId, $entryId, (int) $repost['entry_id']];
    }

    /**
     * Obrat účtu (MD − D) na řádcích zápisů s danou hodnotou střediska.
     *
     * @param list<int> $entryIds
     */
    private function turnoverOf(string $account, int $center, array $entryIds): float
    {
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.amount ELSE -l.amount END), 0)
            FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
            JOIN journal_entry_line_dimensions d ON d.supplier_id = l.supplier_id AND d.line_id = l.id AND d.dimension_type_id = ? AND d.dimension_value_id = ?
            WHERE l.supplier_id = ? AND a.account_code = ? AND l.entry_id IN ({$marks})");
        $stmt->execute([$this->centerType, $center, $this->supplierId, $account, ...$entryIds]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Obrat účtů na řádcích zápisů BEZ dané hodnoty střediska.
     *
     * @param list<int> $entryIds
     * @param list<string> $accounts
     * @return array<string,float>
     */
    private function turnoverWithout(int $center, array $entryIds, array $accounts): array
    {
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $out = [];
        foreach ($accounts as $account) {
            $stmt = $this->db->pdo()->prepare("SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.amount ELSE -l.amount END), 0)
                FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id AND a.supplier_id = l.supplier_id
                WHERE l.supplier_id = ? AND a.account_code = ? AND l.entry_id IN ({$marks})
                  AND NOT EXISTS (SELECT 1 FROM journal_entry_line_dimensions d WHERE d.supplier_id = l.supplier_id AND d.line_id = l.id AND d.dimension_type_id = ? AND d.dimension_value_id = ?)");
            $stmt->execute([$this->supplierId, $account, ...$entryIds, $this->centerType, $center]);
            $out[$account] = round((float) $stmt->fetchColumn(), 2);
        }
        return $out;
    }

    /** @return array<int,int> */
    private function resultLineById(int $lineId): array
    {
        $dims = $this->assignments->lineDimensions($this->supplierId, [$lineId])[$lineId] ?? [];
        ksort($dims);
        return $dims;
    }

    private function refused(string $code, callable $work): DimensionException
    {
        try {
            $work();
        } catch (DimensionException $e) {
            self::assertSame($code, $e->errorCode, $e->getMessage());
            return $e;
        }
        self::fail('Očekáváno odmítnutí ' . $code);
    }

    /**
     * Zaúčtovaný a stornovaný doklad: [doklad, zápis, protizápis].
     *
     * @return array{0:int,1:int,2:int}
     */
    private function cancelled(string $docType, string $date, ?string $reversalDate = null): array
    {
        $docId = $this->document($docType, $date);
        $entryId = $this->postFor($docType, $docId, $date);
        return [$docId, $entryId, $this->cancel($docType, $docId, $entryId, $reversalDate)];
    }

    private function cancel(string $docType, int $docId, int $entryId, ?string $reversalDate = null): int
    {
        $meta = ['user_id' => $this->userId, 'posted_by' => $this->userId] + ($reversalDate === null ? [] : ['entry_date' => $reversalDate]);
        $this->sync->onCancel($this->supplierId, self::SOURCE[$docType], $docId, $meta);
        [$table, $status] = self::CANCELLED[$docType];
        $this->db->pdo()->prepare("UPDATE {$table} SET status = ? WHERE id = ?")->execute([$status, $docId]);
        $reversal = (int) $this->db->pdo()->query('SELECT reversed_by FROM journal_entries WHERE id = ' . $entryId)->fetchColumn();
        self::assertGreaterThan(0, $reversal);
        return $reversal;
    }

    private function lockUntil(?string $date): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)'
        )->execute([$this->supplierId, $date]);
    }

    private function reverse(int $entryId): int
    {
        return $this->posting->reverse($this->supplierId, $entryId, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
    }

    private function postFor(string $docType, int $docId, string $date): int
    {
        [$balance, $result, $side] = self::ACCOUNTS[$docType];
        return $this->posting->postDocument($this->supplierId, self::SOURCE[$docType], $docId, [
            ['account_code' => $balance, 'side' => $side === 'debit' ? 'credit' : 'debit', 'amount' => 1000.0],
            ['account_code' => $result, 'side' => $side, 'amount' => 1000.0],
        ], ['entry_date' => $date, 'posted' => true, 'posted_by' => $this->userId, 'user_id' => $this->userId]);
    }

    private function document(string $docType, string $date, int $items = 1): int
    {
        $pdo = $this->db->pdo();
        switch ($docType) {
            case 'invoice':
                $pdo->prepare(
                    'INSERT INTO invoices
                        (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                         currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat, paid_total, status,
                         vat_classification_code, created_by)
                     VALUES (?, ?, "invoice", ?, ?, ?, ?, ?, 0, 1000, 0, 1000, 0, "sent", "1", ?)'
                )->execute([$this->supplierId, 'ST' . random_int(100000, 999999), $this->clientId, $date, $date, $date, $this->currencyId, $this->userId]);
                $id = (int) $pdo->lastInsertId();
                for ($i = 0; $i < $items; $i++) {
                    $pdo->prepare(
                        'INSERT INTO invoice_items
                            (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                             vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
                         VALUES (?, "Služba", 1, "ks", ?, ?, 0, ?, 0, ?, ?)'
                    )->execute([$id, 1000 / $items, $this->vatRateId, 1000 / $items, 1000 / $items, $i]);
                }
                return $id;
            case 'purchase_invoice':
                $vendor = $this->client(true);
                $pdo->prepare(
                    'INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                        issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, reverse_charge, is_fixed_asset,
                        total_without_vat, total_vat, total_with_vat, status, vat_classification_code, tax_deductible, created_by)
                     VALUES (?, ?, "SYNTHETIC-1", "{}", "invoice", "none", ?, ?, ?, ?, ?, 1, 0, 0, 1000, 0, 1000, "booked", "40", 1, ?)'
                )->execute([$this->supplierId, $vendor, $date, $date, $date, $date, $this->currencyId, $this->userId]);
                $id = (int) $pdo->lastInsertId();
                $pdo->prepare(
                    'INSERT INTO purchase_invoice_items (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                        vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index, vat_classification_code)
                     VALUES (?, "Služba", 1, "ks", 1000, ?, 0, 1000, 0, 1000, 0, "40")'
                )->execute([$id, $this->vatRateId]);
                return $id;
            case 'cash_document':
                $pdo->prepare("INSERT INTO cash_registers (supplier_id, name, currency_code, account_code, is_default, is_active)
                               VALUES (?, 'Pokladna', 'CZK', '211', 0, 1)")->execute([$this->supplierId]);
                $register = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, description, total_amount, status)
                               VALUES (?, ?, 'out', 'other', ?, 'Výdaj', 1000, 'posted')")->execute([$this->supplierId, $register, $date]);
                return (int) $pdo->lastInsertId();
            case 'other_item':
                $pdo->prepare("INSERT INTO other_items (supplier_id, side, title, issued_on, due_on, amount, status)
                               VALUES (?, 'payable', 'Závazek', ?, ?, 1000, 'posted')")->execute([$this->supplierId, $date, $date]);
                return (int) $pdo->lastInsertId();
        }
        throw new \LogicException($docType);
    }

    /** @return array<int,int> */
    private function header(string $docType, int $docId): array
    {
        return $this->assignments->documentDimensions($this->supplierId, $docType, $docId)['header'];
    }

    /** @return list<int> */
    private function lineIds(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id');
        $stmt->execute([$this->supplierId, $entryId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<mixed> */
    private function column(int $entryId, string $column): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT {$column} FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY line_no, id");
        $stmt->execute([$this->supplierId, $entryId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Dimenze, rozpady a jejich původ řádků zápisu v pořadí line_no (bez id, aby šel
     * zápis porovnat s protizápisem).
     *
     * @return list<array{dimensions:array<int,int>, splits:array<mixed>, origins:array<mixed>}>
     */
    private function lines(int $entryId): array
    {
        $ids = $this->lineIds($entryId);
        $dims = $this->assignments->lineDimensions($this->supplierId, $ids);
        $splits = $this->assignments->lineSplits($this->supplierId, $ids);
        $origins = $this->assignments->lineOrigins($this->supplierId, $ids);
        $splitOrigins = $this->assignments->lineSplitOrigins($this->supplierId, $ids);
        $out = [];
        foreach ($ids as $id) {
            $d = $dims[$id] ?? [];
            ksort($d);
            $o = $origins[$id] ?? [];
            ksort($o);
            $so = $splitOrigins[$id] ?? [];
            ksort($so);
            $out[] = ['dimensions' => $d, 'splits' => $splits[$id] ?? [], 'origins' => $o, 'split_origins' => $so];
        }
        return $out;
    }

    /** Výsledkový řádek zápisu (druhý řádek, {@see postFor()}). @return array{dimensions:array<int,int>, splits:array<mixed>, origins:array<mixed>} */
    private function resultLine(int $entryId): array
    {
        return $this->lines($entryId)[1];
    }

    /**
     * @param list<int> $ids
     * @param array<int,int|null> $dimensions
     * @return array{status:int, body:array<string,mixed>}
     */
    private function bulk(array $ids, array $dimensions): array
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/accounting/dimensions/documents/invoices/bulk')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant'])
            ->withParsedBody(['ids' => $ids, 'dimensions' => $dimensions]);
        $resp = $this->action->bulkDocuments($req, new Psr7Response(), ['doc' => 'invoices']);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    private function supplier(string $name): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, ?, ?, ?, "double_entry")'
        )->execute([$name, $this->czId, 'cancelled-dimensions-' . uniqid() . '@example.invalid', $this->currencyId, $this->vatRateId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE supplier SET supplier_group_id = NULL WHERE id = ?')->execute([$id]);
        return $id;
    }

    private function client(bool $vendor = false): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "partner@example.invalid", "cs", ?, ?, ?)'
        )->execute([$this->supplierId, $vendor ? 'Dodavatel' : 'Odběratel', $this->czId, $this->currencyId, (int) !$vendor, (int) $vendor]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function value(int $typeId, string $code): int
    {
        return (int) $this->dimensions->createValue($this->supplierId, $typeId, ['code' => $code, 'name' => 'Hodnota ' . $code])['id'];
    }
}
