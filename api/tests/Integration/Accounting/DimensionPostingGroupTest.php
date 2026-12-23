<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionDefaultRepository;
use MyInvoice\Repository\DimensionRuleRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionAccountMapService;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionImplicationService;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\DocumentJournalSync;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\DocumentRepostService;
use MyInvoice\Service\Accounting\InvoicePostingProposal;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Migration\MoneyS3\DimensionImporter;
use MyInvoice\Service\Migration\MoneyS3\ImportContext;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
use MyInvoice\Service\Migration\Pohoda\ContractImporter;
use MyInvoice\Service\Migration\Pohoda\CostCenterImporter;
use MyInvoice\Service\Migration\Pohoda\PohodaContext;
use MyInvoice\Service\Migration\Pohoda\PohodaSplitDimension;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Převzatý doklad účtovaný více zápisy ({@see DocumentPostingGroup}): zdroj nese jen první zápis,
 * ostatní drží jen vazba skupiny. Dimenze dokladu se promítají do všech a typy, které doklad
 * neurčuje, na převzatých řádcích zůstávají.
 */
#[Group('integration')]
final class DimensionPostingGroupTest extends TestCase
{
    private const YEAR = 2096;

    private Connection $db;
    private PostingService $posting;
    private DimensionService $dimensions;
    private DimensionAssignmentRepository $assignments;
    private AccountingPeriodRepository $periods;

    private int $supplierId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private int $czId = 0;
    private int $periodId = 0;
    private int $projectType = 0;
    private int $centerType = 0;
    private bool $inTx = false;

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
            $seeder = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $this->userId === 0 || $this->czId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/currency/vat_rate/user/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             VALUES ("Dimenze uzavřeného období", "Testovací 1", "Praha", "11000", ?, ?, ?, ?, "double_entry")'
        )->execute([$this->czId, 'closed-dimensions-' . uniqid() . '@example.invalid', $this->currencyId, $this->vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();

        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', supplier_group_id = NULL WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->dimensions->setEnabled($this->supplierId, true);
        $types = $this->dimensions->ensureDefaultTypes($this->supplierId, ['projekt', 'stredisko']);
        $this->projectType = $types['project'];
        $this->centerType = $types['cost_center'];
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    /** @return array<string,array{0:string, 1:bool}> */
    public static function documentGroups(): array
    {
        return [
            'přijatá, přímý a vlastněný' => ['purchase_invoice', true],
            'přijatá, jen vlastněné' => ['purchase_invoice', false],
            'vydaná, přímý a vlastněný' => ['invoice', true],
            'vydaná, jen vlastněné' => ['invoice', false],
        ];
    }

    #[DataProvider('documentGroups')]
    public function testDocumentDimensionsReachEveryEntryOfGroup(string $type, bool $direct): void
    {
        $a = $this->value($this->projectType, 'G-A');
        [$doc, $entries] = $this->group($type, $direct);

        $result = $this->dimensions->saveDocument($this->supplierId, $type, $doc, [$this->projectType => $a], null);

        self::assertSame(4, $result['restamp']['lines']);
        self::assertFalse($result['restamp']['needs_repost']);
        foreach ($entries as $entry) {
            foreach ($this->dims($entry) as $dims) self::assertSame([$this->projectType => $a], $dims, 'Zápis #' . $entry);
        }

        $this->dimensions->saveDocument($this->supplierId, $type, $doc, [], null);
        foreach ($entries as $entry) {
            foreach ($this->dims($entry) as $dims) self::assertSame([], $dims, 'Odebraný typ zmizí ze všech zápisů.');
        }
    }

    public function testHeaderSplitReachesOwnedEntry(): void
    {
        $a = $this->value($this->projectType, 'S-A');
        $b = $this->value($this->projectType, 'S-B');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null, false,
            [0 => [$this->projectType => [['value_id' => $a, 'share' => 0.6], ['value_id' => $b, 'share' => 0.4]]]]);
        foreach ($entries as $entry) {
            foreach (array_keys($this->linesOf($entry)) as $line) {
                self::assertCount(2, $this->assignments->entryLineSplits($this->supplierId, $entry)[$line][$this->projectType] ?? []);
            }
        }
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null, false, []);
        foreach ($entries as $entry) self::assertSame([], $this->assignments->entryLineSplits($this->supplierId, $entry));
    }

    /** @return array<string,array{0:bool}> */
    public static function takenOver(): array
    {
        return ['doklad s jediným převzatým zápisem' => [false], 'skupina zápisů' => [true]];
    }

    #[DataProvider('takenOver')]
    public function testTakenOverLineTypesSurviveDocumentChange(bool $group): void
    {
        $project = $this->value($this->projectType, 'T-P');
        $center = $this->value($this->centerType, 'T-C');
        [$doc, $entries] = $group ? $this->group('purchase_invoice', true) : $this->single();
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $center]);

        self::assertSame(0, $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null)['restamp']['lines'],
            'Uložení beze změny převzaté řádky nemění.');
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);
        foreach ($entries as $entry) {
            foreach ($this->dims($entry) as $dims) {
                self::assertEquals([$this->projectType => $project, $this->centerType => $center], $dims);
            }
        }
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);
        foreach ($entries as $entry) {
            foreach ($this->dims($entry) as $dims) self::assertSame([$this->centerType => $center], $dims);
        }
    }

    public function testNativeEntryStillTakesWholeDocumentSet(): void
    {
        $center = $this->value($this->centerType, 'N-C');
        $doc = $this->purchase('NATIVE', [[1_000.00, 210.00]]);
        $entry = $this->postPurchase($doc);
        $this->stampLines($entry, [$this->centerType => $center]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);
        foreach ($this->dims($entry) as $dims) self::assertSame([], $dims, 'Doklad zaúčtovaný v aplikaci přepisuje celou sadu jako dosud.');
    }

    public function testRuleDefaultDoesNotOverwriteTakenOverValue(): void
    {
        $imported = $this->value($this->centerType, 'R-IMP');
        $default = $this->value($this->centerType, 'R-DEF');
        $project = $this->value($this->projectType, 'R-P');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->stampLines($entries[0], [$this->centerType => $imported]);
        (new DimensionRuleService($this->db))->create($this->supplierId, [
            'dimension_type_id' => $this->centerType, 'account_mask' => '5', 'enforcement' => 'warning', 'default_value_id' => $default,
        ]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);

        self::assertSame($imported, $this->expenseDims($entries[0])[$this->centerType] ?? null, 'Převzatá hodnota má přednost před výchozí.');
        self::assertSame($default, $this->expenseDims($entries[1])[$this->centerType] ?? null, 'Prázdný typ se doplní jako u vlastního zápisu.');
    }

    public function testItemsPostedByLinesKeepTheirCombinationWithoutRepost(): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'I-A'), $this->value($this->centerType, 'I-B'), $this->value($this->centerType, 'I-C')];
        $project = $this->value($this->projectType, 'I-P');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);
        foreach ([$a, $b] as $i => $value) {
            foreach ($this->linesOf($entries[$i]) as $id => $line) {
                // Převzatý typ mimo doklad nesmí shodě řádku s položkou bránit.
                $this->assignments->replaceLineDimensions($this->supplierId, $id, str_starts_with((string) $line['account_code'], '5')
                    ? [$this->centerType => $value, $this->projectType => $project] : []);
            }
        }

        $same = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);
        self::assertFalse($same['restamp']['needs_repost'], 'Položky už mají každá svůj zápis, rozdělovat není co.');
        self::assertSame(0, $same['restamp']['lines']);
        self::assertSame($a, $this->expenseDims($entries[0])[$this->centerType] ?? null);
        self::assertSame($b, $this->expenseDims($entries[1])[$this->centerType] ?? null);

        // Odebraná dimenze položky z řádku zmizí, typ mimo doklad zůstane.
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c], []);
        self::assertEquals([$this->centerType => $c, $this->projectType => $project], $this->expenseDims($entries[1]));
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $a]]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], []);
        foreach ($entries as $entry) self::assertSame([$this->projectType => $project], $this->expenseDims($entry), 'Zápis #' . $entry);
    }

    public function testOwnedEntryInClosedPeriodRefusesWholeChange(): void
    {
        $a = $this->value($this->projectType, 'C-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $next = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $this->db->pdo()->prepare('UPDATE journal_entries SET period_id = ?, entry_date = ? WHERE id = ?')->execute([$next, (self::YEAR + 1) . '-01-10', $entries[1]]);
        $this->periods->setStatus($next, $this->supplierId, 'closed');
        $calls = [
            fn () => $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null),
            fn () => $this->dimensions->previewDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null),
            fn () => $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $a]], 'document', false),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Zápis skupiny v uzavřeném období musí změnu odmítnout.');
            } catch (DimensionException $e) {
                self::assertSame('period_not_open', $e->errorCode);
            }
            foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([], $dims);
            self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
        }
    }

    #[DataProvider('takenOver')]
    public function testUnchangedSaveInClosedPeriodPassesWithTakenOverTypes(bool $group): void
    {
        $center = $this->value($this->centerType, 'U-C');
        [$doc, $entries] = $group ? $this->group('purchase_invoice', true) : $this->single();
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $center]);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');

        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);

        self::assertSame(0, $result['restamp']['lines']);
        foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([$this->centerType => $center], $dims);
    }

    public function testPreviewEqualsSaveOverWholeGroup(): void
    {
        $a = $this->value($this->projectType, 'P-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $preview = $this->dimensions->previewDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);
        self::assertEqualsCanonicalizing($entries, array_values(array_unique(array_column($preview['lines'], 'entry_id'))));
        foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([], $dims, 'Náhled nic neuloží.');
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);
        $saved = [];
        foreach ($entries as $entry) $saved += $this->dims($entry);
        self::assertEquals(array_column($preview['lines'], 'dimensions', 'id'), $saved);
    }

    public function testBulkActionCoversGroupAndRestoresIt(): void
    {
        $a = $this->value($this->projectType, 'B-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $change = [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $a]];
        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, $change, 'document', true);
        self::assertCount(4, array_filter($dry['after'], static fn (array $r): bool => $r['kind'] === 'line'));
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, $change, 'document', false, $dry['fingerprint_before']);
        self::assertSame($dry['fingerprint_after'], $done['fingerprint_after']);
        self::assertSame([$this->projectType => $a], $this->expenseDims($entries[1]));

        $manual = $this->value($this->projectType, 'B-M');
        $this->stampLines($entries[1], [$this->projectType => $manual]);
        try {
            $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);
            self::fail('Změna vlastněného zápisu po akci se musí poznat.');
        } catch (DimensionException $e) {
            self::assertSame('changed_after_apply', $e->errorCode);
        }
        $this->stampLines($entries[1], [$this->projectType => $a]);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);
        foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([], $dims);
    }

    public function testBulkActionFromBeforeGroupSnapshotCanBeRestored(): void
    {
        $a = $this->value($this->projectType, 'O-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        // Stav po akci starší verze: hlavička a přímý zápis změněné, vlastněný ne, otisk bez jeho řádků.
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], []);
        $this->stampLines($entries[0], [$this->projectType => $a]);
        $row = static fn (string $kind, ?int $no, ?int $line, array $dims): array => ['kind' => $kind, 'no' => $no, 'line_id' => $line, 'dimensions' => $dims, 'splits' => []];
        $after = [$row('header', 0, null, [$this->projectType => $a])];
        $before = [$row('header', 0, null, [])];
        foreach (array_keys($this->linesOf($entries[0])) as $line) {
            $after[] = $row('line', null, $line, [$this->projectType => $a]);
            $before[] = $row('line', null, $line, []);
        }
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $before, DimensionService::snapshotFingerprint($after));
        foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([], $dims);
        self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
    }

    public function testReversedMemberIsLeftAloneAndLiveOwnedChanges(): void
    {
        $a = $this->value($this->projectType, 'X-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->posting->reverse($this->supplierId, $entries[0], ['posted_by' => $this->userId]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);
        foreach ($this->dims($entries[0]) as $dims) self::assertSame([], $dims);
        foreach ($this->dims($entries[1]) as $dims) self::assertSame([$this->projectType => $a], $dims);
    }

    public function testSourceLocksCoverOwnedEntries(): void
    {
        [$doc, $entries] = $this->group('purchase_invoice', false);
        $locked = (new DimensionPeriodGuard($this->db))->lockSources($this->supplierId, [['purchase_invoice', $doc]]);
        self::assertSame($entries, array_keys($locked), 'Seznam zápisů, který si z dokladu berou zámky i pojistky, obsahuje vlastněné zápisy.');
        self::assertSame(['purchase_invoice:' . $doc], array_values(array_unique(array_column($locked, 'posting_source'))));
    }

    public function testProjectReassignmentReachesOwnedEntry(): void
    {
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $pdo = $this->db->pdo();
        $client = (int) $pdo->query('SELECT vendor_id FROM purchase_invoices WHERE id = ' . $doc)->fetchColumn();
        $pdo->prepare('INSERT INTO projects (client_id, name, currency_id) VALUES (?, "Zakázka skupiny", ?)')->execute([$client, $this->currencyId]);
        $project = (int) $pdo->lastInsertId();
        self::assertSame(4, $this->posting->restampProjectDimension($this->supplierId, 'purchase_invoice', $doc, $project));
        foreach ($this->linesOf($entries[1]) as $line) self::assertSame($project, (int) $line['project_id']);
    }

    #[DataProvider('drivingEntryOrders')]
    public function testAccountDrivingDimensionOfOwnedEntryNeedsRepost(bool $drivingFirst): void
    {
        $a = $this->drivingValue('D-A', '501.100');
        $b = $this->drivingValue('D-B', '501.200');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], ...($drivingFirst ? ['501.100', '518'] : ['518', '501.100']));
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], []);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $a]);

        $preview = $this->dimensions->previewDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);
        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);

        self::assertTrue($result['restamp']['needs_repost']);
        self::assertTrue($result['restamp']['account_change']);
        self::assertTrue($preview['restamp']['account_change'], 'Náhled hlásí totéž co uložení.');
        self::assertSame($a, $this->expenseDims($entries[$drivingFirst ? 0 : 1])[$this->centerType] ?? null, 'Řádek na analytice staré hodnoty se potichu nepřerazítkuje.');
        self::assertSame($b, $this->expenseDims($entries[$drivingFirst ? 1 : 0])[$this->centerType] ?? null);
    }

    /** @return array<string,array{0:bool}> */
    public static function drivingEntryOrders(): array
    {
        return ['účtotvorný řádek v posledním zápisu' => [false], 'v prvním zápisu' => [true]];
    }

    /** Odebraný typ se uloží i na řádek, kterému účtotvorná dimenze změnit nejde; přeúčtování by ho jinak vrátilo. */
    public function testRemovedTypeLeavesLineBlockedByAccountDrivingDimension(): void
    {
        $a = $this->drivingValue('E-A', '501.100');
        $b = $this->drivingValue('E-B', '501.200');
        $project = $this->value($this->projectType, 'E-P');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], '518', '501.100');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a, $this->projectType => $project], []);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $a, $this->projectType => $project]);

        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);

        self::assertTrue($result['restamp']['account_change']);
        self::assertSame([$this->centerType => $a], $this->expenseDims($entries[1]));
        self::assertSame([$this->centerType => $b], $this->expenseDims($entries[0]));
    }

    public function testAccrualTakesAnalyticFromOwnedEntry(): void
    {
        $a = $this->drivingValue('Y-A', '501.100');
        [$doc] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], '518', '501.100');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], []);
        $item = (int) $this->db->pdo()->query('SELECT id FROM purchase_invoice_items WHERE purchase_invoice_id = ' . $doc)->fetchColumn();
        self::assertSame([$item => ['501.100' => 1.0]], $this->posting->itemAccountsByDimension($this->supplierId, 'purchase_invoice', $doc, [$item => '501']));
    }

    /** @return array<string,array{0:string}> */
    public static function importers(): array
    {
        return ['Money S3' => ['money'], 'POHODA střediska' => ['pohoda_center'], 'POHODA členění' => ['pohoda_split']];
    }

    #[DataProvider('importers')]
    public function testImportDerivesHeaderFromWholeGroup(string $importer): void
    {
        [$a, $b] = [$this->value($this->centerType, 'M-A'), $this->value($this->centerType, 'M-B')];
        [$mixed, $mixedEntries] = $this->group('purchase_invoice', true);
        [$same, $sameEntries] = $this->group('purchase_invoice', false);
        $this->stampLines($mixedEntries[0], [$this->centerType => $a]);
        $this->stampLines($mixedEntries[1], [$this->centerType => $b]);
        foreach ($sameEntries as $entry) $this->stampLines($entry, [$this->centerType => $a]);

        $this->importHeaders($importer);

        self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $mixed)['header'], 'Různá střediska řádků hlavičku nemají.');
        self::assertSame([$this->centerType => $a], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $same)['header']);
    }

    #[DataProvider('importers')]
    public function testImportLeavesHeaderOfGroupReachingClosedPeriod(string $importer): void
    {
        if ($importer === 'pohoda_center') {
            // Převod středisek období neposuzuje u žádného dokladu; hlídá se tu shoda se zápisem z jiného období.
            $other = $this->value($this->centerType, 'Z-B');
        }
        $a = $this->value($this->centerType, 'Z-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $next = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $this->db->pdo()->prepare('UPDATE journal_entries SET period_id = ?, entry_date = ? WHERE id = ?')->execute([$next, (self::YEAR + 1) . '-01-10', $entries[1]]);
        $this->stampLines($entries[0], [$this->centerType => $a]);
        if (isset($other)) $this->stampLines($entries[1], [$this->centerType => $other]);
        $this->periods->setStatus($next, $this->supplierId, 'closed');

        $this->importHeaders($importer);

        self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
    }

    /** @return array<string,array{0:string}> odkud doklad dědí výchozí středisko */
    public static function defaultSources(): array
    {
        return ['klient' => ['client'], 'zakázka' => ['project'], 'produkt' => ['product']];
    }

    #[DataProvider('defaultSources')]
    public function testInheritedDefaultDoesNotOverwriteTakenOverValue(string $source): void
    {
        $imported = $this->value($this->centerType, 'H-IMP');
        $default = $this->value($this->centerType, 'H-DEF');
        $project = $this->value($this->projectType, 'H-P');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->inheritedDefault($source, $doc, $default);
        $this->stampLines($entries[0], [$this->centerType => $imported]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);

        self::assertEquals([$this->centerType => $imported, $this->projectType => $project], $this->expenseDims($entries[0]), 'Výchozí hodnota převzatou nepřepíše.');
        self::assertEquals([$this->centerType => $default, $this->projectType => $project], $this->expenseDims($entries[1]), 'Prázdný typ výchozí hodnota doplní.');

        // Středisko zadané na dokladu přepíše všechno; po odebrání nastoupí výchozí hodnota.
        $own = $this->value($this->centerType, 'H-OWN');
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $own], null);
        if ($source !== 'product') self::assertSame($own, $this->expenseDims($entries[0])[$this->centerType] ?? null);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);
        self::assertSame($source === 'product' ? $imported : $default, $this->expenseDims($entries[0])[$this->centerType] ?? null);
    }

    public function testUnchangedSaveInClosedPeriodPassesWithInheritedDefault(): void
    {
        $imported = $this->value($this->centerType, 'V-IMP');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->inheritedDefault('client', $doc, $this->value($this->centerType, 'V-DEF'));
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $imported]);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');

        self::assertSame(0, $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null)['restamp']['lines']);
    }

    /** Hlavičku odvozenou starším převodem jen z prvního zápisu změna jiného typu do ostatních nerozšíří. */
    public function testHeaderDivergingFromLinesDoesNotSpread(): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'J-A'), $this->value($this->centerType, 'J-B'), $this->value($this->centerType, 'J-C')];
        $project = $this->value($this->projectType, 'J-P');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], []);
        $this->stampLines($entries[0], [$this->centerType => $a]);
        $this->stampLines($entries[1], [$this->centerType => $b]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a, $this->projectType => $project], null);
        self::assertEquals([$this->centerType => $b, $this->projectType => $project], $this->expenseDims($entries[1]));

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c], null);
        foreach ($entries as $entry) self::assertSame([$this->centerType => $c], $this->expenseDims($entry), 'Změněný typ platí pro celý doklad.');
    }

    public function testItemValueMissingInWholeGroupNeedsRepost(): void
    {
        [$a, $b] = [$this->value($this->centerType, 'K-A'), $this->value($this->centerType, 'K-B')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], null);

        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], [2 => [$this->centerType => $b]]);

        self::assertTrue($result['restamp']['needs_repost'], 'Hodnotu druhé položky žádný řádek nenese, úspěch by byl zavádějící.');
        foreach ($entries as $entry) self::assertSame($a, $this->expenseDims($entry)[$this->centerType] ?? null);

        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['518', 'debit', 500.0], ['321', 'credit', 1_500.0]]);
        self::assertEquals([$a => 1000.0, $b => 500.0], $this->totalsBy($entry, $this->centerType), 'Vyžádané přeúčtování hodnotu položky do deníku dostane.');
    }

    #[DataProvider('takenOver')]
    public function testBulkRestoreReturnsTakenOverValuesWithOrigin(bool $group): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'L-A'), $this->value($this->centerType, 'L-B'), $this->value($this->centerType, 'L-C')];
        [$doc, $entries] = $group ? $this->group('purchase_invoice', true) : $this->single();
        foreach ($entries as $i => $entry) {
            foreach (array_keys($this->linesOf($entry)) as $line) {
                $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $i === 0 ? $a : $b],
                    [$this->centerType => ['origin' => 'module', 'ref' => 'prevod']]);
            }
        }
        $origins = fn (): array => array_map(fn (int $entry): array => $this->assignments->entryLineOrigins($this->supplierId, $entry), $entries);
        $before = [array_map($this->dims(...), $entries), $origins()];
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'document', false);
        foreach ($entries as $entry) self::assertSame($c, $this->expenseDims($entry)[$this->centerType] ?? null);
        // Hodnotu, která se mezitím přestala používat, musí jít vrátit taky.
        $this->db->pdo()->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$a]);

        // Snímek prochází v úloze přes JSON.
        $target = json_decode(json_encode($done['before'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $target, $done['fingerprint_after']);

        self::assertTrue($restored['changed']);
        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertEquals($before, [array_map($this->dims(...), $entries), $origins()]);
    }

    public function testRestoreOfActionFromBeforeGroupSnapshotKeepsOwnedValues(): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'M-1'), $this->value($this->centerType, 'M-2'), $this->value($this->centerType, 'M-3')];
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c], []);
        $this->stampLines($entries[0], [$this->centerType => $c]);
        $this->stampLines($entries[1], [$this->centerType => $b]);
        $row = static fn (string $kind, ?int $no, ?int $line): array => ['kind' => $kind, 'no' => $no, 'line_id' => $line, 'dimensions' => [], 'splits' => []];
        $snapshot = function (int $value) use ($row, $entries): array {
            $rows = [$row('header', 0, null)];
            foreach (array_keys($this->linesOf($entries[0])) as $line) $rows[] = $row('line', null, $line);
            return array_map(fn (array $r): array => ['dimensions' => [$this->centerType => $value]] + $r, $rows);
        };

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $snapshot($a), DimensionService::snapshotFingerprint($snapshot($c)));

        self::assertSame([$this->centerType => $a], $this->expenseDims($entries[0]));
        self::assertSame([$this->centerType => $b], $this->expenseDims($entries[1]), 'Zápis, kterého se starší akce nedotkla, zůstal.');
    }

    /** @return array<string,array{0:string}> */
    public static function fillScopes(): array
    {
        return ['hlavička' => ['document'], 'položky' => ['items']];
    }

    #[DataProvider('fillScopes')]
    public function testBulkFillKeepsTakenOverValuesAndFillsEmptyLines(string $scope): void
    {
        [$a, $c] = [$this->value($this->centerType, 'N-A'), $this->value($this->centerType, 'N-B')];
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->stampLines($entries[0], [$this->centerType => $a]);

        $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'fill', 'value_id' => $c]], $scope, false);

        self::assertSame($a, $this->expenseDims($entries[0])[$this->centerType] ?? null, 'Doplňuje se jen prázdné.');
        self::assertSame($c, $this->expenseDims($entries[1])[$this->centerType] ?? null);
    }

    public function testFrozenDimensionsOfOwnedEntryRefuseChange(): void
    {
        $a = $this->value($this->projectType, 'F-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $next = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE journal_entries SET period_id = ?, entry_date = ? WHERE id = ?')->execute([$next, (self::YEAR + 1) . '-01-10', $entries[1]]);
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, source_type, source_id, posted_at) VALUES (?, ?, ?, 'closing', ?, NOW())")
            ->execute([$this->supplierId, $next, (self::YEAR + 1) . '-12-31', $next]);
        try {
            $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);
            self::fail('Dimenze zmrazené uzavřením knih se nesmí změnit ani přes vlastněný zápis.');
        } catch (DimensionException $e) {
            self::assertSame('period_not_open', $e->errorCode);
        }
        self::assertSame([], $this->expenseDims($entries[0]));
    }

    /** Uložení beze změny nic nedoplňuje ani na řádky, které typ nemají, takže v uzavřeném období projde. */
    #[DataProvider('unchangedSources')]
    public function testUnchangedSaveLeavesEmptyTakenOverLines(string $source): void
    {
        $a = $this->value($this->centerType, 'Q-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $header = [];
        if ($source === 'header') {
            $header = [$this->centerType => $a];
            $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, $header, []);
            $this->assignments->replaceLineDimensions($this->supplierId, array_key_first($this->linesOf($entries[0])), $header);
        } else {
            $this->inheritedDefault('client', $doc, $a);
        }
        $before = array_map($this->dims(...), $entries);

        $open = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, $header, null);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        $closed = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, $header, null);

        self::assertSame([0, 0], [$open['restamp']['lines'], $closed['restamp']['lines']]);
        self::assertSame($before, array_map($this->dims(...), $entries));
    }

    /** @return array<string,array{0:string}> */
    public static function unchangedSources(): array
    {
        return ['hlavička' => ['header'], 'výchozí hodnota klienta' => ['client']];
    }

    /** Rozdíl položek, který tu byl už před uložením, nevyžaduje přeúčtování a zamčené datum neblokuje jinou změnu. */
    public function testUnrelatedChangePassesInLockedDateWithDivergingItems(): void
    {
        [$a, $b, $x] = [$this->value($this->centerType, 'R-A'), $this->value($this->centerType, 'R-B'), $this->value($this->centerType, 'R-X')];
        $project = $this->value($this->projectType, 'R-P');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $x]);
        $this->lockUntil(self::YEAR . '-12-31');

        self::assertFalse($this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null)['restamp']['needs_repost']);
        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);

        self::assertFalse($result['restamp']['needs_repost']);
        foreach ($entries as $entry) self::assertEquals([$this->centerType => $x, $this->projectType => $project], $this->expenseDims($entry));
    }

    public function testInvoicePostedByLinesTakesHeaderProjectWithoutRepost(): void
    {
        [$a, $b] = [$this->value($this->centerType, 'S-A'), $this->value($this->centerType, 'S-B')];
        $project = $this->value($this->projectType, 'S-P');
        [$doc, $entries] = $this->group('invoice', true);
        $item = $this->db->pdo()->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
            total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Položka", 1, "ks", ?, ?, 0, ?, 0, ?, ?)');
        foreach ([1000, 500] as $i => $amount) $item->execute([$doc, $amount, $this->vatRateId, $amount, $amount, $i]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);
        foreach ([$a, $b] as $i => $value) $this->stampLines($entries[$i], [$this->centerType => $value]);
        $this->lockUntil(self::YEAR . '-12-31');

        $result = $this->dimensions->saveDocument($this->supplierId, 'invoice', $doc, [$this->projectType => $project], null);

        self::assertFalse($result['restamp']['needs_repost']);
        foreach ([$a, $b] as $i => $value) {
            foreach ($this->dims($entries[$i]) as $dims) self::assertEquals([$this->centerType => $value, $this->projectType => $project], $dims);
        }
    }

    public function testBulkRestorePassesInLockedDate(): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'T-A'), $this->value($this->centerType, 'T-B'), $this->value($this->centerType, 'T-C')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);
        foreach ([$a, $b] as $i => $value) $this->stampLines($entries[$i], [$this->centerType => $value]);
        $this->lockUntil(self::YEAR . '-12-31');
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'items', false);

        $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame([$a, $b], array_map(fn (int $entry): ?int => $this->expenseDims($entry)[$this->centerType] ?? null, $entries));
    }

    /** Přeúčtování sestaví zápis z dokladu; hodnoty původního programu, které doklad neukazuje, přejdou na nové řádky. */
    #[DataProvider('takenOver')]
    public function testRepostCarriesTakenOverValues(bool $group): void
    {
        [$x, $y, $c] = [$this->value($this->centerType, 'U-X'), $this->value($this->centerType, 'U-Y'), $this->value($this->centerType, 'U-C')];
        [$p, $q] = [$this->value($this->projectType, 'U-P'), $this->value($this->projectType, 'U-Q')];
        [$doc, $entries] = $group ? $this->group('purchase_invoice', true, [[1_500.00, 0.0]]) : $this->single();
        $this->stampLines($entries[0], [$this->centerType => $x, $this->projectType => $p]);
        if ($group) $this->stampLines($entries[1], [$this->centerType => $y, $this->projectType => $p]);
        $lines = $group
            ? [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]
            : array_map(static fn (array $l): array => [$l['account_code'], $l['side'], (float) $l['amount']], array_values($this->linesOf($entries[0])));
        $repost = fn (): int => $this->repost($doc, $lines);
        $byAccount = function (int $entry): array {
            $dims = $this->dims($entry);
            $out = [];
            foreach ($this->linesOf($entry) as $id => $line) $out[(string) $line['account_code']] = $dims[$id];
            return $out;
        };

        $first = $byAccount($entry = $repost());
        self::assertEquals([$this->centerType => $x, $this->projectType => $p], $first['518']);
        if ($group) {
            self::assertEquals([$this->centerType => $y, $this->projectType => $p], $first['501']);
            self::assertEquals([$this->projectType => $p], $first['321'], 'Sloučený řádek přebírá jen typ, ve kterém se původní řádky shodují.');
        }

        // Další změna dokladu i další přeúčtování chrání přenesené hodnoty stejně.
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $q], null);
        self::assertEquals([$this->centerType => $x, $this->projectType => $q], $byAccount($entry)['518']);
        $entry = $repost();
        self::assertEquals([$this->centerType => $x, $this->projectType => $q], $byAccount($entry)['518']);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c], null);
        self::assertSame([$this->centerType => $c], $byAccount($entry)['518'], 'Typ změněný na dokladu hodnotu přepíše, odebraný zmizí.');
    }

    /** Výchozí hodnotu, kterou řádku dalo MyÚčto, chrání jen převzaté hodnoty: po změně nastavení se určí znovu. */
    public function testDefaultAssignedByAppIsNotTakenOver(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'W-X'), $this->value($this->centerType, 'W-Y')];
        $project = $this->value($this->projectType, 'W-P');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $this->inheritedDefault('client', $doc, $x);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);
        self::assertSame($x, $this->expenseDims($entries[1])[$this->centerType] ?? null);

        $this->inheritedDefault('client', $doc, $y);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);
        foreach ($entries as $entry) self::assertEquals([$this->centerType => $y, $this->projectType => $project], $this->expenseDims($entry));

        $this->inheritedDefault('client', $doc, $x);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        self::assertSame(0, $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null)['restamp']['lines']);
    }

    /** Zakázka ze smlouvy POHODY patří na řádky všech zápisů dokladu. */
    public function testContractProjectReachesOwnedEntries(): void
    {
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $pdo = $this->db->pdo();
        $vendor = (int) $pdo->query('SELECT vendor_id FROM purchase_invoices WHERE id = ' . $doc)->fetchColumn();
        $pdo->prepare('INSERT INTO projects (client_id, name, currency_id) VALUES (?, "Smlouva", ?)')->execute([$vendor, $this->currencyId]);
        $project = (int) $pdo->lastInsertId();
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $class = new \ReflectionClass(PohodaContext::class);
        $ctx = $class->newInstanceWithoutConstructor();
        $class->getProperty('supplierId')->setValue($ctx, $this->supplierId);
        $class->getProperty('protocol')->setValue($ctx, new ImportProtocol('import'));

        (new \ReflectionMethod(ContractImporter::class, 'linkDocumentsToProjects'))
            ->invoke($container->get(ContractImporter::class), $ctx, ['purchase_invoice' => [$doc => 77]], [['value' => 77, 'project' => $project]]);

        foreach ($entries as $entry) {
            foreach ($this->linesOf($entry) as $line) self::assertSame($project, (int) $line['project_id'], 'Zápis #' . $entry);
        }
    }

    /** Výchozí středisko dokladu ustoupí převzatému i v textovém sloupci a náhled ukáže totéž co zápis. */
    public function testRepostKeepsCostCenterColumnInLineWithDimension(): void
    {
        [$default, $imported] = [$this->linkedCenter('ZA-1'), $this->linkedCenter('ZA-2')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        $this->inheritedDefault('client', $doc, $default);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $imported]);
        $lines = [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]];

        $preview = $this->service(InvoicePostingProposal::class)->prepared($this->supplierId, 'purchase_invoice', $doc, self::lines($lines), self::YEAR . '-06-15');
        $entry = $this->repost($doc, $lines);

        self::assertSame(['ZA-2', 'ZA-2', 'ZA-2'], array_column($preview, 'cost_center'));
        self::assertSame(['ZA-2', 'ZA-2', 'ZA-2'], array_column($this->linesOf($entry), 'cost_center'));
        foreach ($this->dims($entry) as $dims) self::assertSame([$this->centerType => $imported], $dims);
    }

    /** V jednoduchém zápisu nese převzatou hodnotu i saldokontní strana dvojice. */
    public function testRepostInSingleFormSharesCarriedValueWithinPair(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'ZB-X'), $this->value($this->centerType, 'ZB-Y')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        foreach ([$x, $y] as $i => $value) {
            foreach ($this->linesOf($entries[$i]) as $id => $line) {
                if (str_starts_with((string) $line['account_code'], '5')) $this->assignments->replaceLineDimensions($this->supplierId, $id, [$this->centerType => $value]);
            }
        }
        $this->db->pdo()->prepare("INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, ?, 'single')")
            ->execute([$this->supplierId, self::YEAR . '-01-01']);

        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]);

        $byAmount = [];
        $dims = $this->dims($entry);
        foreach ($this->linesOf($entry) as $id => $line) $byAmount[(int) $line['amount']][] = $dims[$id];
        self::assertSame([[$this->centerType => $x], [$this->centerType => $x]], $byAmount[1000]);
        self::assertSame([[$this->centerType => $y], [$this->centerType => $y]], $byAmount[500]);
    }

    /** Oprava dokladu v uzavřeném roce nesmí zahodit hodnoty, které přeneslo dřívější přeúčtování. */
    public function testForceReconcileAfterRepostKeepsCarriedValues(): void
    {
        $project = $this->value($this->projectType, 'ZC-P');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->projectType => $project]);
        $this->repost($doc, [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        $year = date('Y');
        $this->periods->create($this->supplierId, (int) $year, $year . '-01-01', $year . '-12-31');

        $result = $this->service(DocumentJournalSync::class)->reconcileForceEdit($this->supplierId, 'purchase_invoice', $doc, ['posted_by' => $this->userId]);

        foreach ($this->dims((int) $result['new_entry_id']) as $dims) self::assertSame([$this->projectType => $project], $dims);
    }

    /** Řádky rozdělené podle položek se dalším přeúčtováním znovu nedělí, ani když doklad dědí výchozí hodnotu. */
    public function testRepeatedRepostDoesNotSplitItemLinesAgain(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'ZD-P'), $this->value($this->projectType, 'ZD-Q')];
        [$default, $x] = [$this->value($this->centerType, 'ZD-D'), $this->value($this->centerType, 'ZD-X')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);
        $this->inheritedDefault('client', $doc, $default);
        $this->stampLines($entries[0], [$this->projectType => $p, $this->centerType => $x]);
        $this->stampLines($entries[1], [$this->projectType => $q]);

        foreach ([1, 2] as $_) {
            $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['518', 'debit', 500.0], ['321', 'credit', 1_500.0]]);
            $dims = $this->dims($entry);
            $byAmount = [];
            foreach ($this->linesOf($entry) as $id => $line) $byAmount[(int) $line['amount']][] = $dims[$id];
            self::assertCount(3, $dims);
            self::assertEquals([[$this->projectType => $p, $this->centerType => $x]], $byAmount[1000]);
            self::assertEquals([[$this->projectType => $q, $this->centerType => $default]], $byAmount[500]);
        }
    }

    /** Ze dvou stejně velkých řádků převezme položka hodnoty toho, který nese její dimenzi. */
    public function testEqualAmountsArePairedByDocumentDimension(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'ZE-P'), $this->value($this->projectType, 'ZE-Q')];
        [$x, $y] = [$this->value($this->centerType, 'ZE-X'), $this->value($this->centerType, 'ZE-Y')];
        $doc = $this->purchase('EQ-' . uniqid(), [[500.00, 0.0], [500.00, 0.0]]);
        $entries = [];
        foreach ([[$q, $y], [$p, $x]] as [$project, $center]) {
            $entries[] = $entry = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines([['518', 'debit', 500.0], ['321', 'credit', 500.0]]),
                ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
            $this->stampLines($entry, [$this->projectType => $project, $this->centerType => $center]);
        }
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, $entries);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $entry = (int) $this->service(DocumentJournalSync::class)->repostForceEdit($this->supplierId, 'purchase_invoice', $doc, ['posted_by' => $this->userId]);

        $centers = [];
        foreach ($this->dims($entry) as $dims) if (isset($dims[$this->projectType])) $centers[$dims[$this->projectType]] = $dims[$this->centerType] ?? null;
        self::assertEquals([$p => $x, $q => $y], $centers);
    }

    /** Změněné výchozí účtotvorné středisko nesmí v zamčeném datu zablokovat uložení jiného typu. */
    public function testChangedAccountDrivingDefaultDoesNotBlockOtherChangeInLockedDate(): void
    {
        $a = $this->drivingValue('ZF-A', '501.100');
        $b = $this->drivingValue('ZF-B', '501.200');
        [$p, $q] = [$this->value($this->projectType, 'ZF-P'), $this->value($this->projectType, 'ZF-Q')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], '518', '501.100');
        $this->inheritedDefault('client', $doc, $a);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $p], null);
        self::assertEquals([$this->centerType => $a, $this->projectType => $p], $this->expenseDims($entries[1]));
        $this->inheritedDefault('client', $doc, $b);
        $this->lockUntil(self::YEAR . '-12-31');

        $same = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $p], null);
        $changed = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $q], null);

        self::assertSame([false, false], [$same['restamp']['needs_repost'], $changed['restamp']['needs_repost']]);
        self::assertEquals([$this->centerType => $a, $this->projectType => $q], $this->expenseDims($entries[1]));
    }

    /** Nativní doklad přeúčtování sestaví jen z dokladu: ruční hodnota řádku se nepřenáší. */
    public function testNativeRepostTakesOnlyDocumentDimensions(): void
    {
        [$project, $manual] = [$this->value($this->projectType, 'ZG-P'), $this->value($this->centerType, 'ZG-M')];
        $doc = $this->purchase('NAT-' . uniqid(), [[1_000.00, 210.00]]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);
        $entry = $this->postPurchase($doc);
        $lines = array_map(static fn (array $l): array => [$l['account_code'], $l['side'], (float) $l['amount']], array_values($this->linesOf($entry)));
        foreach ([fn (): int => $this->repost($doc, $lines), fn (): int => $this->postPurchase($doc),
            fn (): int => (int) $this->service(DocumentJournalSync::class)->repostForceEdit($this->supplierId, 'purchase_invoice', $doc, ['posted_by' => $this->userId])] as $path) {
            $this->stampLines($entry, [$this->projectType => $project, $this->centerType => $manual]);
            $entry = $path();
            foreach ($this->dims($entry) as $dims) self::assertSame([$this->projectType => $project], $dims);
        }
        $this->stampLines($entry, [$this->projectType => $project, $this->centerType => $manual]);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');
        $year = date('Y');
        $this->periods->create($this->supplierId, (int) $year, $year . '-01-01', $year . '-12-31');
        $new = (int) $this->service(DocumentJournalSync::class)->reconcileForceEdit($this->supplierId, 'purchase_invoice', $doc, ['posted_by' => $this->userId])['new_entry_id'];
        foreach ($this->dims($new) as $dims) self::assertSame([$this->projectType => $project], $dims);
    }

    /** Hromadná akce nad přeúčtovaným dokladem jde vrátit včetně přenesených hodnot. */
    public function testBulkRestoreAfterRepostReturnsCarriedValues(): void
    {
        [$x, $c] = [$this->value($this->centerType, 'ZH-X'), $this->value($this->centerType, 'ZH-C')];
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        $this->stampLines($entries[0], [$this->centerType => $x]);
        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]);
        $before = $this->dims($entry);
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'document', false);
        self::assertNotSame($before, $this->dims($entry));

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);

        self::assertSame($before, $this->dims($entry));
    }

    /** Vydaná faktura účtovaná po položkách se přeúčtováním podle položek znovu nedělí. */
    public function testRepostOfInvoicePostedByLinesKeepsLines(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'ZI-P'), $this->value($this->projectType, 'ZI-Q')];
        [$x, $y] = [$this->value($this->centerType, 'ZI-X'), $this->value($this->centerType, 'ZI-Y')];
        [$doc, $entries] = $this->group('invoice', true);
        $item = $this->db->pdo()->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
            total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Položka", 1, "ks", ?, ?, 0, ?, 0, ?, ?)');
        foreach ([1000, 500] as $i => $amount) $item->execute([$doc, $amount, $this->vatRateId, $amount, $amount, $i]);
        // Obě položky na jednom účtu, jinak by je rozlišil už účet.
        $this->db->pdo()->prepare("UPDATE journal_entry_lines SET account_id = (SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '602') WHERE entry_id = ? AND side = 'credit'")
            ->execute([$this->supplierId, $entries[1]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);
        $this->stampLines($entries[0], [$this->projectType => $p, $this->centerType => $x]);
        $this->stampLines($entries[1], [$this->projectType => $q, $this->centerType => $y]);

        foreach ([1, 2] as $_) {
            $entry = $this->repost($doc, [['311', 'debit', 1_500.0], ['602', 'credit', 1_000.0], ['602', 'credit', 500.0]], 'invoice');
            $dims = $this->dims($entry);
            $byAmount = [];
            foreach ($this->linesOf($entry) as $id => $line) $byAmount[(int) $line['amount']][] = $dims[$id];
            self::assertCount(3, $dims);
            self::assertEquals([[$this->projectType => $p, $this->centerType => $x]], $byAmount[1000]);
            self::assertEquals([[$this->projectType => $q, $this->centerType => $y]], $byAmount[500]);
        }
    }

    /** Hodnotu doplněnou v deníku podle manuálu další uložení ani přeúčtování nezahodí. */
    public function testManualValueAddedAfterRepostSurvives(): void
    {
        [$x, $p] = [$this->value($this->centerType, 'ZJ-X'), $this->value($this->projectType, 'ZJ-P')];
        [$doc] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        $lines = [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]];
        $entry = $this->repost($doc, $lines);
        $this->dimensions->saveEntryLines($this->supplierId, $entry, array_fill_keys(array_keys($this->linesOf($entry)), [$this->centerType => $x]));

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $p], null);
        foreach ($this->dims($entry) as $dims) self::assertEquals([$this->centerType => $x, $this->projectType => $p], $dims);
        foreach ($this->dims($this->repost($doc, $lines)) as $dims) self::assertEquals([$this->centerType => $x, $this->projectType => $p], $dims);
    }

    /** Je-li účtotvorná Činnost odvozená ze střediska, jeho změna na dokladu si řekne o přeúčtování. */
    public function testChangedSourceOfAccountDrivingActivityNeedsRepost(): void
    {
        [$doc, $entries, $activity, $main, , , $b] = $this->drivingActivity('ZK');

        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);

        self::assertTrue($result['restamp']['needs_repost']);
        self::assertTrue($result['restamp']['account_change']);
        self::assertSame($main, $this->expenseDims($entries[1])[$activity] ?? null);
    }

    /** Převod středisek POHODY posuzuje doklad bez skupiny jen podle zápisů převáděného období. */
    public function testCenterImportJudgesUngroupedDocumentByOwnPeriod(): void
    {
        [$a, $b] = [$this->value($this->centerType, 'ZL-A'), $this->value($this->centerType, 'ZL-B')];
        $doc = $this->purchase('IMP-' . uniqid(), [[1_000.00, 210.00]]);
        $first = $this->postPurchase($doc);
        $next = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $reversal = $this->posting->reverse($this->supplierId, $first, ['entry_date' => (self::YEAR + 1) . '-01-10', 'posted_by' => $this->userId]);
        $second = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $doc, $this->posting->buildFromPurchaseInvoice($this->supplierId, $doc),
            ['entry_date' => (self::YEAR + 1) . '-01-10', 'posted_by' => $this->userId]);
        self::assertNotSame($first, $second);
        self::assertGreaterThan(0, $reversal);
        $this->stampLines($first, [$this->centerType => $a]);
        $this->stampLines($second, [$this->centerType => $b]);

        $this->importHeaders('pohoda_center');

        self::assertSame([$this->centerType => $a], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
    }

    /** Změněné částky položek vydané faktury se rozdělí nově; částka, která náhodou sedí na původní řádek, je celá nezíská. */
    public function testChangedInvoiceItemsAreSplitAgain(): void
    {
        [$doc, $p, $q, $x, $y] = $this->invoiceByLines('ZM');
        $this->invoiceItems($doc, [600, 400]);

        $entry = $this->repost($doc, [['311', 'debit', 1_000.0], ['602', 'credit', 1_000.0]], 'invoice');

        $byAmount = [];
        foreach ($this->dims($entry) as $id => $dims) $byAmount[(int) $this->linesOf($entry)[$id]['amount']] = $dims;
        self::assertEquals([$this->projectType => $p, $this->centerType => $x], $byAmount[600] ?? null);
        self::assertEquals([$this->projectType => $q, $this->centerType => $y], $byAmount[400] ?? null);
    }

    /** Výchozí hodnota pravidla na řádcích nesmí při dalším přeúčtování způsobit nové dělení. */
    public function testRuleDefaultDoesNotSplitInvoiceLinesAgain(): void
    {
        [$doc, $p, $q] = $this->invoiceByLines('ZN');
        $type = (int) $this->dimensions->createType($this->supplierId, ['code' => 'oddeleni', 'name' => 'Oddělení'])['id'];
        $value = $this->value($type, 'ZN-T');
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $type, 'account_mask' => '602', 'enforcement' => 'none', 'default_value_id' => $value,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        foreach ([1, 2, 3] as $_) {
            $entry = $this->repost($doc, [['311', 'debit', 1_500.0], ['602', 'credit', 1_000.0], ['602', 'credit', 500.0]], 'invoice');
            $byAmount = [];
            foreach ($this->dims($entry) as $id => $dims) $byAmount[(int) $this->linesOf($entry)[$id]['amount']][] = [$dims[$this->projectType] ?? null, $dims[$type] ?? null];
            self::assertSame([[$p, $value]], $byAmount[1000]);
            self::assertSame([[$q, $value]], $byAmount[500]);
        }
    }

    /** Položka s rozpadem dimenze si při přeúčtování nechá svůj řádek vcelku. */
    public function testItemSplitDoesNotSplitInvoiceLinesAgain(): void
    {
        [$doc, $p, $q] = $this->invoiceByLines('ZO');
        $shares = [$p => 0.5, $q => 0.5];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $doc, [], [2 => [$this->projectType => $q]]);
        $this->assignments->replaceDocumentSplits($this->supplierId, 'invoice', $doc, [1 => [$this->projectType => $shares]]);
        $entries = $this->db->pdo()->query("SELECT l.id FROM journal_entry_lines l JOIN journal_document_postings p ON p.entry_id = l.entry_id
            WHERE p.supplier_id = {$this->supplierId} AND l.side = 'credit' AND l.amount = 1000")->fetchAll(PDO::FETCH_COLUMN);
        $this->assignments->replaceLineDimensions($this->supplierId, (int) $entries[0], []);
        $this->assignments->replaceLineSplits($this->supplierId, (int) $entries[0], [$this->projectType => $shares]);

        $entry = $this->repost($doc, [['311', 'debit', 1_500.0], ['602', 'credit', 1_000.0], ['602', 'credit', 500.0]], 'invoice');

        $lines = $this->linesOf($entry);
        self::assertCount(3, $lines);
        $splits = $this->assignments->entryLineSplits($this->supplierId, $entry);
        foreach ($lines as $id => $line) {
            if ($line['side'] === 'credit' && (int) $line['amount'] === 1000) self::assertTrue(DimensionAssignmentRepository::sameSplits([$this->projectType => $shares], $splits[$id] ?? []));
        }
    }

    /** Položka přeřazená na jinou zakázku: přeúčtování dá součty podle položek, ne podle původních řádků. */
    #[DataProvider('documentTypes')]
    public function testRepostAfterItemMovedToNewProjectMatchesItems(string $type): void
    {
        [$doc, $p, $q] = $this->byLines($type, 'ZP');
        $r = $this->value($this->projectType, 'ZP-R');

        $saved = $this->dimensions->saveDocument($this->supplierId, $type, $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $r]]);
        $entry = $this->repost($doc, self::byLinesPosting($type), $type);

        self::assertTrue($saved['restamp']['needs_repost']);
        self::assertEquals([$p => 1000.0, $r => 500.0], $this->totalsBy($entry, $this->projectType));
    }

    /** Přesun hodnoty mezi položkami nechá obě zakázky v deníku, ale s cizími součty: doklad se musí přeúčtovat. */
    #[DataProvider('swappedPostings')]
    public function testSwappedItemProjectsNeedRepost(string $type, bool $merged): void
    {
        [$doc, $p, $q, $x, $y] = $this->byLines($type, 'ZQ');

        $saved = $this->dimensions->saveDocument($this->supplierId, $type, $doc, [], [1 => [$this->projectType => $q], 2 => [$this->projectType => $p]]);
        self::assertTrue($saved['restamp']['needs_repost']);
        $entry = $this->repost($doc, $merged ? ($type === 'invoice' ? [['311', 'debit', 1_500.0], ['602', 'credit', 1_500.0]] : [['518', 'debit', 1_500.0], ['321', 'credit', 1_500.0]])
            : self::byLinesPosting($type), $type);

        self::assertEquals([$q => 1000.0, $p => 500.0], $this->totalsBy($entry, $this->projectType));
        // Středisko uživatel nezměnil: zůstává u své částky.
        self::assertEquals([$x => 1000.0, $y => 500.0], $this->totalsBy($entry, $this->centerType));
        self::assertFalse($this->dimensions->saveDocument($this->supplierId, $type, $doc, [], null)['restamp']['needs_repost']);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function swappedPostings(): array
    {
        return ['vydaná po řádcích' => ['invoice', false], 'vydaná jedním řádkem' => ['invoice', true],
            'přijatá po řádcích' => ['purchase_invoice', false], 'přijatá jedním řádkem' => ['purchase_invoice', true]];
    }

    /** Změna zakázky položky na rozvahovém účtu nesmí tvrdit, že nesedí nákladové řádky, a to ani v zamčeném období. */
    public function testItemOnBalanceAccountDoesNotRequireRepost(): void
    {
        [$p, $q, $r] = [$this->value($this->projectType, 'ZX-P'), $this->value($this->projectType, 'ZX-Q'), $this->value($this->projectType, 'ZX-R')];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0], [300.0, 0.0]], [['042', 1_000.0, []], ['518', 500.0, [$this->projectType => $q]], ['518', 300.0, []]]);
        $this->db->pdo()->prepare("UPDATE purchase_invoice_items SET expense_account_code = '042' WHERE purchase_invoice_id = ? AND order_index = 0")->execute([$doc]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);
        $this->lockUntil(self::YEAR . '-12-31');

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $r], 2 => [$this->projectType => $q]]);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertSame([$this->projectType => $q], $this->expenseDims($entries[1]));
    }

    /**
     * Náklad s neodečtenou DPH: prohozené zakázky se poznají, i když se částky liší méně než o sazbu daně.
     *
     * @param list<array{0:float,1:float}> $items
     */
    #[DataProvider('nonDeductibleItems')]
    public function testSwapIsFoundInCostsWithNonDeductibleVat(array $items): void
    {
        [$p, $q] = [$this->value($this->projectType, 'ZY-P'), $this->value($this->projectType, 'ZY-Q')];
        [$first, $second] = [array_sum($items[0]), array_sum($items[1])];
        [$doc] = $this->takenOverLines($items, [['518', $first, [$this->projectType => $p]], ['518', $second, [$this->projectType => $q]]]);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET vat_deduction = 'none' WHERE id = ?")->execute([$doc]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $q], 2 => [$this->projectType => $p]]);
        $entry = $this->repost($doc, [['518', 'debit', $first], ['518', 'debit', $second], ['321', 'credit', $first + $second]]);

        self::assertTrue($saved['restamp']['needs_repost']);
        self::assertEquals([$q => $first, $p => $second], $this->totalsBy($entry, $this->projectType));
    }

    /** @return array<string,array{0:list<array{0:float,1:float}>}> */
    public static function nonDeductibleItems(): array
    {
        return ['stejná sazba' => [[[1_000.0, 120.0], [1_080.0, 129.6]]], 'různé sazby' => [[[1_000.0, 120.0], [1_000.0, 210.0]]]];
    }

    /** Cizí měna a položky s různou sazbou neodečtené DPH: řádky sedí, změna střediska hlavičky výzvu nevyvolá. */
    public function testForeignCurrencyWithMixedVatDoesNotRequireRepost(): void
    {
        [$a, $h, $n] = [$this->value($this->centerType, 'ZZ-A'), $this->value($this->centerType, 'ZZ-H'), $this->value($this->centerType, 'ZZ-N')];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 210.0], [500.0, 0.0]], [['518', 30_250.0, [$this->centerType => $a]], ['518', 12_500.0, [$this->centerType => $h]]]);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET vat_deduction = 'none', exchange_rate = 25, currency_id = (SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1) WHERE id = ?")->execute([$doc]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $h], [1 => [$this->centerType => $a]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $n], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertSame([$this->centerType => $a], $this->expenseDims($entries[0]));
        self::assertSame([$this->centerType => $n], $this->expenseDims($entries[1]));
    }

    /**
     * Každá položka má v převzatém zápisu svůj řádek, ať leží na kterémkoli účtu: změna střediska hlavičky
     * přepíše jen řádek, který ho z hlavičky měl, a přeúčtovat není co.
     *
     * @param list<array{0:float,1:float}> $items první má vlastní středisko, ostatní středisko hlavičky
     * @param list<array{0:string,1:float}> $posting účet a částka řádků ve stejném pořadí
     */
    #[DataProvider('itemsOnOwnLines')]
    public function testHeaderChangeKeepsItemsPostedOnOwnLines(array $items, array $posting): void
    {
        [$a, $h, $n] = [$this->value($this->centerType, 'YF-A'), $this->value($this->centerType, 'YF-H'), $this->value($this->centerType, 'YF-N')];
        foreach ($posting as $i => [$account, $amount]) $posting[$i][] = [$this->centerType => $i === 0 ? $a : $h];
        [$doc, $entries] = $this->takenOverLines($items, $posting);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $h], [1 => [$this->centerType => $a]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $n], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        foreach ($entries as $i => $entry) self::assertSame([$this->centerType => $i === 0 ? $a : $n], $this->expenseDims($entry));
    }

    /** @return array<string,array{0:list<array{0:float,1:float}>, 1:list<array{0:string,1:float}>}> */
    public static function itemsOnOwnLines(): array
    {
        return [
            'dva účty' => [[[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_000.0], ['501', 500.0]]],
            'řádek vyrovnání' => [[[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_000.0], ['518', 500.0], ['548', 0.4]]],
            'záporná položka' => [[[1_000.0, 0.0], [-100.0, 0.0]], [['518', 1_000.0], ['518', -100.0]]],
        ];
    }

    /**
     * Stejné středisko zadané všem položkám dostanou všechny jejich řádky, i když se položky liší zakázkou
     * a řádek se k položce přiřadit nedá. Závazek ho z položek nedostane.
     *
     * @param list<float> $amounts
     */
    #[DataProvider('commonItemValues')]
    public function testValueSetOnAllItemsReachesTheirLines(array $amounts, bool $header, ?string $posted, bool $bulk): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YL-P'), $this->value($this->projectType, 'YL-Q')];
        [$c1, $c2, $z] = [$this->value($this->centerType, 'YL-1'), $this->value($this->centerType, 'YL-2'), $this->value($this->centerType, 'YL-Z')];
        $old = match ($posted) { 'doklad' => [$this->centerType => $c1], 'jiné' => [$this->centerType => $z], default => [] };
        $projects = count($amounts) === 1 ? [[]] : [[$this->projectType => $p], [$this->projectType => $q]];
        $posting = [];
        foreach ($amounts as $i => $amount) $posting[] = ['518', $amount, $projects[$i] + $old];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], $posting);
        $before = $posted === 'doklad' && !$header ? [$this->centerType => $c1] : [];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, $header ? [$this->centerType => $c1] : [],
            [1 => [$this->projectType => $p] + $before, 2 => [$this->projectType => $q] + $before]);

        if ($bulk) {
            $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c2]], 'items', false);
        } else {
            $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, $header ? [$this->centerType => $c1] : [],
                [1 => [$this->projectType => $p, $this->centerType => $c2], 2 => [$this->projectType => $q, $this->centerType => $c2]]);
            self::assertFalse($saved['restamp']['needs_repost']);
        }

        foreach ($entries as $i => $entry) {
            self::assertEquals($projects[$i] + [$this->centerType => $c2], $this->expenseDims($entry));
            $payable = array_find_key($this->linesOf($entry), static fn (array $line): bool => $line['account_code'][0] === '3');
            self::assertNotSame($c2, $this->dims($entry)[$payable][$this->centerType] ?? null);
        }
    }

    /** @return array<string,array{0:list<float>,1:bool,2:?string,3:bool}> */
    public static function commonItemValues(): array
    {
        $lines = [1_000.0, 500.0];
        return [
            'změna' => [$lines, false, 'doklad', false],
            'nově zadané' => [$lines, false, null, false],
            'hlavička má jiné' => [$lines, true, 'doklad', false],
            'řádek nese cizí hodnotu' => [$lines, false, 'jiné', false],
            'jeden sloučený řádek' => [[1_500.0], false, 'doklad', false],
            'hromadná akce' => [$lines, false, 'doklad', true],
        ];
    }

    /** Hlavička, kterou všechny položky přebíjejí stejným střediskem, na jejich řádek nepatří ani po změně. */
    #[DataProvider('overriddenHeaders')]
    public function testChangedHeaderDoesNotReplaceValueOfAllItems(bool $removed): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YO-P'), $this->value($this->projectType, 'YO-Q')];
        [$c1, $c2, $c3] = [$this->value($this->centerType, 'YO-1'), $this->value($this->centerType, 'YO-2'), $this->value($this->centerType, 'YO-3')];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_500.0, [$this->centerType => $c2]]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c1],
            [1 => [$this->projectType => $p, $this->centerType => $c2], 2 => [$this->projectType => $q, $this->centerType => $c2]]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, $removed ? [] : [$this->centerType => $c3], null);

        self::assertSame([$this->centerType => $c2], $this->expenseDims($entries[0]));
    }

    /** @return array<string,array{0:bool}> */
    public static function overriddenHeaders(): array
    {
        return ['jiná hlavička' => [false], 'hlavička bez střediska' => [true]];
    }

    /** Změna jiného typu nedoplní sloučenému řádku středisko hlavičky, když ho položky mají jinak. */
    #[DataProvider('itemCenters')]
    public function testOtherChangeDoesNotFillHeaderValueOverriddenByItems(bool $bothItems): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YP-P'), $this->value($this->projectType, 'YP-Q')];
        [$c1, $c2] = [$this->value($this->centerType, 'YP-1'), $this->value($this->centerType, 'YP-2')];
        $type = (int) $this->dimensions->createType($this->supplierId, ['code' => 'oddeleni', 'name' => 'Oddělení'])['id'];
        $t = $this->value($type, 'YP-T');
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_500.0, []]]);
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $this->centerType, 'account_mask' => '5', 'enforcement' => 'none', 'default_value_id' => $this->value($this->centerType, 'YP-9'),
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
        $items = [1 => [$this->projectType => $p, $this->centerType => $c2], 2 => [$this->projectType => $q] + ($bothItems ? [$this->centerType => $c2] : [])];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c1], $items);

        $changed = array_map(static fn (array $dims): array => $dims + [$type => $t], $items);
        $preview = $this->dimensions->previewDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c1], $changed);
        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $c1], $changed);

        // Kde se položky liší, zůstane řádek prázdný: hodnota pravidla by se s dokladem rozešla bez výzvy k přeúčtování.
        $expected = [$type => $t] + ($bothItems ? [$this->centerType => $c2] : []);
        self::assertEquals($expected, $this->expenseDims($entries[0]));
        self::assertContainsEquals($expected, array_column($preview['lines'], 'dimensions'));
        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertArrayNotHasKey('kept_empty', $saved);
        self::assertArrayNotHasKey('kept_empty', $preview);

        $entry = $this->repost($doc, [['518', 'debit', 1_500.0], ['321', 'credit', 1_500.0]]);
        self::assertEquals($bothItems ? [$c2 => 1_500.0] : [$c2 => 1_000.0, $c1 => 500.0], $this->totalsBy($entry, $this->centerType));
    }

    /** @return array<string,array{0:bool}> */
    public static function itemCenters(): array
    {
        return ['obě položky stejné' => [true], 'jen jedna' => [false]];
    }

    /** Vrácení akce v zamčeném datu nežádá rozdělení řádku, který byl společný a prázdný už před ní. */
    public function testBulkRestorePassesInLockedDateOverSharedLine(): void
    {
        [$a, $b, $c] = [$this->value($this->centerType, 'YT-A'), $this->value($this->centerType, 'YT-B'), $this->value($this->centerType, 'YT-C')];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_500.0, []]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);
        $this->lockUntil(self::YEAR . '-12-31');

        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'document', false);
        self::assertSame([$this->centerType => $c], $this->expenseDims($entries[0]));
        $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame([], $this->expenseDims($entries[0]));
    }

    /** Povinné středisko, které převzatému řádku chybělo už před hromadnou akcí, ji neblokuje a vrácení ho nechá prázdné. */
    #[DataProvider('requiredCenters')]
    public function testBulkActionOverLineWithoutRequiredCenterCanBeReverted(bool $itemsDiffer): void
    {
        [$c1, $c2] = [$this->value($this->centerType, 'YS-1'), $this->value($this->centerType, 'YS-2')];
        $project = $this->value($this->projectType, 'YS-P');
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_500.0, []]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], $itemsDiffer ? [1 => [$this->centerType => $c1], 2 => [$this->centerType => $c2]] : []);
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $this->centerType, 'account_mask' => '5', 'enforcement' => 'error', 'default_value_id' => $itemsDiffer ? null : $c1,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project]], 'document', false);
        self::assertEquals([$this->projectType => $project] + ($itemsDiffer ? [] : [$this->centerType => $c1]), $this->expenseDims($entries[0]));

        $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);
        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame([], $this->expenseDims($entries[0]));
    }

    /** Činnost odvozená ze středisek položek patří na náklad, ne na rozvahový účet služeb k rozúčtování. */
    public function testActivityImpliedByItemsStaysOffBalanceAccount(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type) VALUES (?, '315.210', 'Služby k rozúčtování', 'asset')")->execute([$this->supplierId]);
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['315.210', 1_000.0, []], ['518', 500.0, []]]);
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplierId]);
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplierId, $this->userId);
        [$activity, $main] = [(int) $catalog['activity']['id'], (int) $catalog['activity']['values']['main']];
        [$a, $b, $project] = [$this->value($this->centerType, 'YV-A'), $this->value($this->centerType, 'YV-B'), $this->value($this->projectType, 'YV-P')];
        foreach ([$a, $b] as $center) (new DimensionImplicationService($this->db))->set($this->supplierId, $center, $main, $this->userId);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->centerType => $a], 2 => [$this->centerType => $b]]);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $project], null);

        $of = fn (int $entry, string $account): array => $this->assignments->entryLineDimensions($this->supplierId, $entry)[array_find_key($this->linesOf($entry), static fn (array $line): bool => $line['account_code'] === $account)] ?? [];
        self::assertSame($project, $of($entries[0], '315.210')[$this->projectType] ?? null);
        self::assertArrayNotHasKey($activity, $of($entries[0], '315.210'));
        self::assertSame($main, $of($entries[1], '518')[$activity] ?? null);
    }

    /**
     * Vrácení akce dá úhradě přesně stav před ní: středisko zadané ručně v deníku i prázdné, které pravidlo udělalo povinným až
     * po akci. Starší snímek řádky úhrad nenese, takže povinnou hodnotu tiše neodebere; chybět smí, co chybí už teď.
     */
    #[DataProvider('paymentRestores')]
    public function testBulkRestoreOfPaidDocument(bool $manual, bool $oldSnapshot, bool $actionOnCenter, bool $refused): void
    {
        [$own, $center, $project] = [$this->value($this->centerType, 'YU-0'), $this->value($this->centerType, 'YU-1'), $this->value($this->projectType, 'YU-P')];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0]], [['518', 1_000.0, []]]);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO cash_registers (supplier_id, name) VALUES (?, "Pokladna YU")')->execute([$this->supplierId]);
        $pdo->prepare('INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, description, total_amount, purchase_invoice_id) VALUES (?, ?, "out", "purchase_payment", ?, "Úhrada", 1000, ?)')
            ->execute([$this->supplierId, (int) $pdo->lastInsertId(), self::YEAR . '-06-20', $doc]);
        $payment = $this->posting->postDocument($this->supplierId, 'cash', (int) $pdo->lastInsertId(), self::lines([['321', 'debit', 1_000.0], ['211', 'credit', 1_000.0]]),
            ['entry_date' => self::YEAR . '-06-20', 'posted_by' => $this->userId]);
        $payable = array_find_key($this->linesOf($payment), static fn (array $line): bool => $line['account_code'] === '321');
        if ($manual) $this->dimensions->saveEntryLines($this->supplierId, $payment, [$payable => [$this->centerType => $own]]);
        $dims = fn (): array => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$payable] ?? [];
        $change = $actionOnCenter ? ['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $center] : ['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $project];
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [$change], 'document', false);
        self::assertSame([$change['type_id'] => $change['value_id']], $applied = $dims());
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $this->centerType, 'account_mask' => '321', 'enforcement' => 'error', 'default_value_id' => null,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
        $shape = static fn (array $rows): array => $oldSnapshot ? array_values(array_filter(array_map(static fn (array $row): array => array_diff_key($row, ['payments' => 1]), $rows), static fn (array $row): bool => empty($row['cascade']))) : $rows;

        try {
            $restored = $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $shape($done['before']), $done['fingerprint_after'], $shape($done['after']));
            self::assertFalse($refused, 'Povinná hodnota úhrady se nesmí tiše odebrat.');
        } catch (DimensionException $e) {
            self::assertTrue($refused, $e->getMessage());
            self::assertSame('dimension_required', $e->errorCode);
            self::assertSame($applied, $dims());
            self::assertSame([$change['type_id'] => $change['value_id']], $this->expenseDims($entries[0]));
            return;
        }

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame($manual ? [$this->centerType => $own] : [], $dims());
        self::assertSame([], $this->expenseDims($entries[0]));
    }

    /** @return array<string,array{0:bool,1:bool,2:bool,3:bool}> */
    public static function paymentRestores(): array
    {
        return [
            'středisko zadané v deníku' => [true, false, true, false], 'úhrada bez střediska' => [false, false, true, false],
            'starší snímek, odebral by středisko' => [false, true, true, true], 'starší snímek, středisko chybělo i předtím' => [false, true, false, false],
        ];
    }

    /** Společná platba dvou dokladů: vrácení akce nad oběma obnoví ruční hodnoty na řádcích platby i s původem. */
    #[DataProvider('sharedPayments')]
    public function testBulkRollbackRestoresSharedPayment(array $takenOver): void
    {
        $values = array_map(fn (string $code): int => $this->value($this->centerType, $code), ['YW-0', 'YW-1', 'YW-2', 'YW-N']);
        [$docs, $payment, [$first, $second, $bank]] = $this->sharedPayment($takenOver);
        foreach ($docs as $doc) $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $values[0]], []);
        $this->dimensions->saveEntryLines($this->supplierId, $payment, [$first => [$this->centerType => $values[1]], $second => [$this->centerType => $values[2]], $bank => []]);
        $before = $this->assignments->entryLineDimensions($this->supplierId, $payment);
        $origins = $this->assignments->entryLineOrigins($this->supplierId, $payment);
        $change = ['ids' => $docs, 'dimensions' => [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $values[3]]]];

        $dry = $this->bulkJob(['kind' => 'dry_run'] + $change);
        $apply = $this->bulkJob(['kind' => 'apply', 'dry_run_job_id' => $dry] + $change);
        self::assertSame([$values[3], $values[3]], array_map(fn (int $line): ?int => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$line][$this->centerType] ?? null, [$first, $second]));
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $this->centerType, 'account_mask' => '321', 'enforcement' => 'error', 'default_value_id' => null,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
        $this->bulkJob(['kind' => 'rollback', 'rollback_of_job_id' => $apply, 'ids' => $docs]);

        self::assertSame($before, $this->assignments->entryLineDimensions($this->supplierId, $payment));
        self::assertEquals($origins, $this->assignments->entryLineOrigins($this->supplierId, $payment));
        foreach ($docs as $doc) self::assertSame([$this->centerType => $values[0]], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
    }

    /** @return array<string,array{0:string}> */
    public static function changedPayments(): array
    {
        return ['přeúčtovaná na místě' => ['repost'], 'přibyla po akci' => ['added'], 'upravená v deníku' => ['manual'], 'akce ji nezměnila, uživatel ano' => ['untouched']];
    }

    /** Úhrada změněná mezi akcí a vrácením: nové řádky se řídí vráceným dokladem, úprava uživatele v deníku zůstane. */
    #[DataProvider('changedPayments')]
    public function testBulkRestoreRespectsLaterPaymentChange(string $case): void
    {
        [$old, $new, $own] = [$this->value($this->centerType, 'YZ-0'), $this->value($this->centerType, 'YZ-1'), $this->value($this->centerType, 'YZ-2')];
        $doc = $this->purchase('YZ-' . uniqid(), [[1_000.0, 0.0]]);
        $this->posting->postDocument($this->supplierId, 'purchase_invoice', $doc, self::lines([['518', 'debit', 1_000.0], ['321', 'credit', 1_000.0]]), ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO cash_registers (supplier_id, name) VALUES (?, "Pokladna YZ")')->execute([$this->supplierId]);
        $register = (int) $pdo->lastInsertId();
        $pay = function (?int $cash) use ($pdo, $doc, $register): array {
            if ($cash === null) {
                $pdo->prepare('INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, description, total_amount, purchase_invoice_id) VALUES (?, ?, "out", "purchase_payment", ?, "Úhrada", 1000, ?)')
                    ->execute([$this->supplierId, $register, self::YEAR . '-06-20', $doc]);
                $cash = (int) $pdo->lastInsertId();
            }
            $entry = $this->posting->postDocument($this->supplierId, 'cash', $cash, self::lines([['321', 'debit', 1_000.0], ['211', 'credit', 1_000.0]]), ['entry_date' => self::YEAR . '-06-20', 'posted_by' => $this->userId]);
            return [$cash, $entry];
        };
        $line = fn (int $entry): int => array_find_key($this->linesOf($entry), static fn (array $l): bool => $l['account_code'] === '321');
        $center = fn (int $entry): ?int => $this->assignments->entryLineDimensions($this->supplierId, $entry)[$line($entry)][$this->centerType] ?? null;
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $old], null);
        [$cash, $payment] = $pay(null);
        if ($case === 'untouched') $this->dimensions->saveEntryLines($this->supplierId, $payment, [$line($payment) => [$this->centerType => $new]]);
        self::assertSame($case === 'untouched' ? $new : $old, $center($payment));
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        self::assertSame($new, $center($payment));
        $before = $line($payment);
        $added = null;
        if ($case === 'repost') {
            self::assertSame($payment, $pay($cash)[1]);
            self::assertNotSame($before, $line($payment));
        } elseif ($case === 'added') {
            $added = $pay(null)[1];
            self::assertSame($new, $center($added));
        } else {
            $this->dimensions->saveEntryLines($this->supplierId, $payment, [$before => [$this->centerType => $own]]);
        }

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame(in_array($case, ['manual', 'untouched'], true) ? $own : $old, $center($payment));
        if ($added !== null) self::assertSame($old, $center($added));
    }

    /** Vrácení jen jednoho dokladu společné platby: bankovní řádek nese podíly podle současných dokladů. */
    #[DataProvider('sharedPayments')]
    public function testPartialRollbackRecomputesBankLine(array $takenOver): void
    {
        [$old, $new] = [$this->value($this->centerType, 'ZA-0'), $this->value($this->centerType, 'ZA-1')];
        [$docs, $payment, [$first, $second, $bank]] = $this->sharedPayment($takenOver);
        foreach ($docs as $doc) $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $old], null);
        $dims = fn (): array => array_map(fn (int $line): ?int => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$line][$this->centerType] ?? null, [$first, $second, $bank]);
        self::assertSame([$old, $old, $old], $dims());
        $change = [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]];
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $docs[0], $change, 'document', false);
        $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $docs[1], $change, 'document', false);
        self::assertSame([$new, $new, $new], $dims());

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $docs[0], $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame([$old, $new, null], $dims());
        self::assertEquals([$old => 0.6, $new => 0.4], array_map(static fn (mixed $share): float => round((float) $share, 4), $this->assignments->entryLineSplits($this->supplierId, $payment)[$bank][$this->centerType]));
    }

    /** Bankovní řádek, který akce nezměnila a změnil ho až druhý doklad, se po vrácení dopočítá z dokladů. */
    public function testRollbackRecomputesBankLineChangedByOtherDocument(): void
    {
        [$old, $new] = [$this->value($this->centerType, 'ZB-0'), $this->value($this->centerType, 'ZB-1')];
        [$docs, $payment, [$first, $second, $bank]] = $this->sharedPayment([true, false]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docs[0], [$this->centerType => $old], null);
        $state = fn (): array => [$this->assignments->entryLineDimensions($this->supplierId, $payment)[$bank] ?? [], $this->assignments->entryLineSplits($this->supplierId, $payment)[$bank] ?? []];
        $before = $state();
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $docs[0], [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        self::assertEquals($before, $state(), 'Druhý doklad středisko nemá, bankovní řádek se nemění.');
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docs[1], [$this->centerType => $new], null);
        self::assertSame([$this->centerType => $new], $state()[0]);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $docs[0], $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame([$old, $new], array_map(fn (int $line): ?int => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$line][$this->centerType] ?? null, [$first, $second]));
        self::assertEquals([$old => 0.6, $new => 0.4], array_map(static fn (mixed $share): float => round((float) $share, 4), $state()[1][$this->centerType]));
    }

    /** @return array<string,array{0:bool}> */
    public static function impliedActivities(): array
    {
        return ['středisko z dokladů' => [false], 'středisko zadané v deníku' => [true]];
    }

    /** Činnost odvozená na kurzovém rozdílu ze střediska jde s ním: dopočtená podle dokladů, u ručního střediska zůstane. */
    #[DataProvider('impliedActivities')]
    public function testRollbackKeepsImpliedActivityWithItsCenter(bool $manualCenter): void
    {
        [$old, $new] = [$this->value($this->centerType, 'ZD-0'), $this->value($this->centerType, 'ZD-1')];
        $project = $this->value($this->projectType, 'ZD-P');
        [$docs, $payment, [, , , $loss]] = $this->sharedPayment([true, false], 50.0);
        $this->db->pdo()->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")->execute([$this->supplierId]);
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplierId, $this->userId);
        [$activity, $main, $economic] = [(int) $catalog['activity']['id'], (int) $catalog['activity']['values']['main'], (int) $catalog['activity']['values']['economic']];
        foreach ([$old => $main, $new => $economic] as $center => $implied) (new DimensionImplicationService($this->db))->set($this->supplierId, $center, $implied, $this->userId);
        $dims = fn (): array => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$loss] ?? [];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $docs[1], [$this->centerType => $old], []);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docs[0], [$this->centerType => $old], null);
        self::assertEquals([$this->centerType => $old, $activity => $main], $dims());
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $docs[0], [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $docs[1], [$this->centerType => $new], null);
        self::assertEquals([$this->centerType => $new, $activity => $economic], $dims());
        if ($manualCenter) {
            // Středisko z deníku a Činnost odvozená z něj; stejnou hodnotu by úprava v deníku nechala s původem z dokladu.
            $this->assignments->replaceLineDimensions($this->supplierId, $loss, []);
            $this->assignments->replaceLineDimensions($this->supplierId, $loss, [$this->centerType => $new, $activity => $economic], [
                $this->centerType => ['origin' => 'explicit', 'ref' => 'journal:' . $payment . ':' . $loss], $activity => ['origin' => 'derived', 'ref' => 'implication:' . $new]]);
        }
        $this->dimensions->saveEntryLines($this->supplierId, $payment, [$loss => [$this->centerType => $new, $activity => $economic, $this->projectType => $project]]);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $docs[0], $done['before'], $done['fingerprint_after'], $done['after']);

        if ($manualCenter) {
            self::assertEquals([$this->centerType => $new, $activity => $economic, $this->projectType => $project], $dims());
            return;
        }
        self::assertSame([$this->projectType => $project], $dims());
        $splits = array_map(static fn (array $shares): array => array_map(static fn (mixed $share): float => round((float) $share, 4), $shares), $this->assignments->entryLineSplits($this->supplierId, $payment)[$loss]);
        self::assertEquals([$this->centerType => [$old => 0.6, $new => 0.4], $activity => [$main => 0.6, $economic => 0.4]], $splits);
    }

    /** Středisko zadané v deníku na řádku zápočtu po akci, která ho vymazala, vrácení nepřepíše hodnotou dokladu. */
    public function testRollbackKeepsManualValueOnSettlement(): void
    {
        [$old, $own] = [$this->value($this->centerType, 'ZC-0'), $this->value($this->centerType, 'ZC-1')];
        $doc = $this->purchase('ZC-' . uniqid(), [[1_000.0, 0.0]]);
        $this->posting->postDocument($this->supplierId, 'purchase_invoice', $doc, self::lines([['518', 'debit', 1_000.0], ['321', 'credit', 1_000.0]]), ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO invoice_settlements (supplier_id, doc_type, doc_id, account_id, amount, settled_on, status)
            SELECT supplier_id, 'purchase_invoice', ?, id, 1000, ?, 'confirmed' FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '211'")->execute([$doc, self::YEAR . '-06-20', $this->supplierId]);
        $settlement = (int) $pdo->lastInsertId();
        $payment = $this->posting->postDocument($this->supplierId, 'settlement', $settlement, self::lines([['321', 'debit', 1_000.0], ['211', 'credit', 1_000.0]]), ['entry_date' => self::YEAR . '-06-20', 'posted_by' => $this->userId]);
        $line = array_find_key($this->linesOf($payment), static fn (array $l): bool => $l['account_code'] === '321');
        $center = fn (): ?int => $this->assignments->entryLineDimensions($this->supplierId, $payment)[$line][$this->centerType] ?? null;
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $old], null);
        self::assertSame($old, $center());
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'clear', 'value_id' => null]], 'document', false);
        self::assertNull($center());
        $this->dimensions->saveEntryLines($this->supplierId, $payment, [$line => [$this->centerType => $own]]);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame($own, $center());
    }

    /** @return array<string,array{0:array{0:bool,1:bool}}> */
    public static function sharedPayments(): array
    {
        return ['dva převzaté' => [[true, true]], 'z MyÚčta a převzatý' => [[false, true]], 'převzatý a z MyÚčta' => [[true, false]]];
    }

    /**
     * Doklady na 600 a 400 uhrazené jedním bankovním pohybem.
     *
     * @param array{0:bool,1:bool} $takenOver
     * @param float $loss kurzová ztráta na 563
     * @return array{0:list<int>, 1:int, 2:list<int>} doklady, zápis úhrady a jeho řádky (321, 321, 221, případně 563)
     */
    private function sharedPayment(array $takenOver, float $loss = 0.0): array
    {
        $pdo = $this->db->pdo();
        $docs = [];
        foreach ([600.0, 400.0] as $i => $amount) {
            if ($takenOver[$i]) {
                $docs[] = $this->takenOverLines([[$amount, 0.0]], [['518', $amount, []]])[0];
                continue;
            }
            $docs[] = $doc = $this->purchase('YW-' . uniqid(), [[$amount, 0.0]]);
            $this->posting->postDocument($this->supplierId, 'purchase_invoice', $doc, self::lines([['518', 'debit', $amount], ['321', 'credit', $amount]]),
                ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        }
        $pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count, matched_count)
            VALUES (?, 'shared.gpc', ?, '1000000005', '0100', 'CZK', ?, 1, 0)")->execute([$this->supplierId, sha1(uniqid('', true)), self::YEAR . '-06-20']);
        $pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description, match_status) VALUES (?, ?, -1000, 'CZK', 'Společná úhrada', 'manual')")
            ->execute([(int) $pdo->lastInsertId(), self::YEAR . '-06-20']);
        $tx = (int) $pdo->lastInsertId();
        foreach ([600, 400] as $i => $amount) {
            $pdo->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount, match_type) VALUES (?, ?, ?, ?, 'manual')")
                ->execute([$this->supplierId, $tx, $docs[$i], $amount]);
        }
        $payment = $this->posting->postDocument($this->supplierId, 'bank', $tx, self::lines([['321', 'debit', 600.0], ['321', 'debit', 400.0], ['221', 'credit', 1_000.0 + $loss], ...($loss > 0 ? [['563', 'debit', $loss]] : [])]),
            ['entry_date' => self::YEAR . '-06-20', 'posted_by' => $this->userId]);
        return [$docs, $payment, array_keys($this->linesOf($payment))];
    }

    /** Spustí hromadnou akci dimenzí a ověří, že prošly všechny doklady. */
    private function bulkJob(array $params): int
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $jobs = $container->get(\MyInvoice\Repository\ImportJobRepository::class);
        $job = $jobs->create($this->supplierId, \MyInvoice\Service\Accounting\Bulk\BulkActionService::SOURCE,
            $params + ['operation' => 'set_dimensions', 'target' => 'purchase_invoice', 'scope' => 'document', 'selection_count' => count($params['ids'])], $this->userId);
        $container->get(\MyInvoice\Service\Accounting\Bulk\BulkActionService::class)->run($job);
        $stmt = $this->db->pdo()->prepare('SELECT status, message FROM accounting_bulk_items WHERE supplier_id = ? AND job_id = ? ORDER BY id');
        $stmt->execute([$this->supplierId, $job]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(count($params['ids']), $items);
        foreach ($items as $item) self::assertNotSame('failed', $item['status'], (string) $item['message']);
        return $job;
    }

    /** @return array<string,array{0:bool}> */
    public static function requiredCenters(): array
    {
        return ['položky se liší' => [true], 'doplněné pravidlem' => [false]];
    }

    /** Výchozí středisko, které řádek už nese, mu zůstane, i když ho jedna položka mezitím přebila. */
    public function testDefaultOnUnassignedLineSurvivesFollowingSaves(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YR-P'), $this->value($this->projectType, 'YR-Q')];
        [$c1, $c2] = [$this->value($this->centerType, 'YR-1'), $this->value($this->centerType, 'YR-2')];
        $type = (int) $this->dimensions->createType($this->supplierId, ['code' => 'oddeleni', 'name' => 'Oddělení'])['id'];
        $t = $this->value($type, 'YR-T');
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_500.0, []]]);
        foreach (array_keys($this->linesOf($entries[0])) as $line) {
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $c1], [$this->centerType => ['origin' => 'entity_default', 'ref' => 'client:1']]);
        }
        $this->inheritedDefault('client', $doc, $c1);
        $items = [1 => [$this->projectType => $p, $this->centerType => $c2], 2 => [$this->projectType => $q]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], $items);

        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);
        self::assertSame([$this->centerType => $c1], $this->expenseDims($entries[0]));
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], array_map(static fn (array $dims): array => $dims + [$type => $t], $items));
        self::assertEquals([$this->centerType => $c1, $type => $t], $this->expenseDims($entries[0]));
    }

    /** Stejný rozpad zadaný všem položkám se chová jako jediná hodnota. */
    public function testSplitSetOnAllItemsReachesTheirLines(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YQ-P'), $this->value($this->projectType, 'YQ-Q')];
        $shares = [$this->value($this->centerType, 'YQ-1') => 0.5, $this->value($this->centerType, 'YQ-2') => 0.5];
        [$doc, $entries] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_000.0, [$this->projectType => $p]], ['518', 500.0, [$this->projectType => $q]]]);
        $items = [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]];
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], $items);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], $items, splits: [1 => [$this->centerType => $shares], 2 => [$this->centerType => $shares]]);

        self::assertFalse($saved['restamp']['needs_repost']);
        foreach ($entries as $i => $entry) {
            self::assertSame([$this->projectType => $i === 0 ? $p : $q], $this->expenseDims($entry));
            $expense = array_find_key($this->linesOf($entry), static fn (array $line): bool => $line['side'] === 'debit');
            self::assertTrue(DimensionAssignmentRepository::sameSplits([$this->centerType => $shares], $this->assignments->entryLineSplits($this->supplierId, $entry)[$expense] ?? []));
        }
    }

    /** Totéž po přeúčtování v MyÚčtu: výzva k dalšímu přeúčtování nevznikne. */
    public function testValueSetOnAllItemsAfterRepost(): void
    {
        [$doc, $p, $q] = $this->byLines('purchase_invoice', 'YM');
        $entry = $this->repost($doc, self::byLinesPosting('purchase_invoice'));
        $c = $this->value($this->centerType, 'YM-C');

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [],
            [1 => [$this->projectType => $p, $this->centerType => $c], 2 => [$this->projectType => $q, $this->centerType => $c]]);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertEquals([$p => 1000.0, $q => 500.0], $this->totalsBy($entry, $this->projectType));
        self::assertEquals([$c => 1500.0], $this->totalsBy($entry, $this->centerType));
    }

    /** Doplněné zúčtování zálohy nenahrazuje žádný řádek, proto nepřebírá středisko nákladu ani závazku. */
    public function testAddedLinesWithoutRemovedOnesTakeOnlyDocumentDimensions(): void
    {
        $x = $this->value($this->centerType, 'YN-X');
        [$doc] = $this->takenOverLines([[1_000.0, 0.0]], [['518', 1_000.0, [$this->centerType => $x]]]);
        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['321', 'credit', 1_000.0]]);
        $kept = array_keys($this->linesOf($entry));
        $version = (int) $this->db->pdo()->query('SELECT row_version FROM journal_entries WHERE id = ' . $entry)->fetchColumn();

        $this->posting->replaceEntryLines($this->supplierId, 'purchase_invoice', $doc, $version, [],
            self::lines([['321', 'debit', 1_000.0], ['314', 'credit', 1_000.0]]), ['user_id' => $this->userId]);

        $added = array_diff_key($this->dims($entry), array_flip($kept));
        self::assertCount(2, $added);
        foreach ($added as $dims) self::assertArrayNotHasKey($this->centerType, $dims);
    }

    /** Totéž u vydané faktury, kde položky nemají vlastní výnosový účet. */
    public function testHeaderChangeKeepsInvoiceItemsOnDifferentAccounts(): void
    {
        [$a, $h, $n] = [$this->value($this->centerType, 'YG-A'), $this->value($this->centerType, 'YG-H'), $this->value($this->centerType, 'YG-N')];
        [$doc, $entries] = $this->group('invoice', true);
        $this->invoiceItems($doc, [1000, 500]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'invoice', $doc, [$this->centerType => $h], [1 => [$this->centerType => $a]]);
        $this->stampLines($entries[0], [$this->centerType => $a]);
        $this->stampLines($entries[1], [$this->centerType => $h]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $doc, [$this->centerType => $n], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertEquals([$a => 1000.0], $this->totalsBy($entries[0], $this->centerType));
        self::assertEquals([$n => 500.0], $this->totalsBy($entries[1], $this->centerType));
    }

    /** Přeúčtování na jiné účty, než jaké položkám dává MyÚčto: další uložení beze změny zápis uzná. */
    public function testUnchangedSaveAfterRepostOnOtherAccountsKeepsItems(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YH-P'), $this->value($this->projectType, 'YH-Q')];
        [$doc] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_000.0, [$this->projectType => $p]], ['501', 500.0, [$this->projectType => $q]]]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);
        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertEquals([$p => 1000.0, $q => 500.0], $this->totalsBy($entry, $this->projectType));
    }

    /** Korunový základ položky z původního programu, který se od přepočtu kurzem liší o haléře. */
    public function testImportedCrownAmountOfItemIsUsed(): void
    {
        [$a, $h, $n] = [$this->value($this->centerType, 'YI-A'), $this->value($this->centerType, 'YI-H'), $this->value($this->centerType, 'YI-N')];
        [$doc, $entries] = $this->takenOverLines([[33.33, 0.0], [66.67, 0.0]], [['518', 833.33, [$this->centerType => $a]], ['518', 1_666.67, [$this->centerType => $h]]]);
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE purchase_invoices SET exchange_rate = 25, currency_id = (SELECT id FROM currencies WHERE code = 'EUR' ORDER BY id LIMIT 1) WHERE id = ?")->execute([$doc]);
        $pdo->prepare('UPDATE purchase_invoice_items SET import_tax_base_czk = IF(order_index = 0, 833.33, 1666.67) WHERE purchase_invoice_id = ?')->execute([$doc]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $h], [1 => [$this->centerType => $a]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $n], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertSame([$this->centerType => $n], $this->expenseDims($entries[1]));
    }

    /** Zaokrouhlení schované v nákladu prohození zakázek nezamaskuje. */
    public function testSwapIsFoundWithRoundingInsideCost(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YJ-P'), $this->value($this->projectType, 'YJ-Q')];
        [$doc] = $this->takenOverLines([[1_000.0, 0.0], [500.4, 0.0]], [['518', 1_000.0, [$this->projectType => $p]], ['518', 500.0, [$this->projectType => $q]]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $q], 2 => [$this->projectType => $p]]);

        self::assertTrue($saved['restamp']['needs_repost']);
    }

    /** Prohození se pozná i u převzatého dokladu, který už byl jednou přeúčtovaný. */
    #[DataProvider('documentTypes')]
    public function testSecondSwapAfterRepostNeedsRepost(string $type): void
    {
        [$doc, $p, $q] = $this->byLines($type, 'YK');
        $this->repost($doc, self::byLinesPosting($type), $type);

        $saved = $this->dimensions->saveDocument($this->supplierId, $type, $doc, [], [1 => [$this->projectType => $q], 2 => [$this->projectType => $p]]);
        $entry = $this->repost($doc, self::byLinesPosting($type), $type);

        self::assertTrue($saved['restamp']['needs_repost']);
        self::assertEquals([$q => 1000.0, $p => 500.0], $this->totalsBy($entry, $this->projectType));
    }

    /** Položka za nulu (doprava zdarma) nebrání rozdělit řádek mezi ostatní položky. */
    public function testZeroItemDoesNotBlockSplit(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YA-P'), $this->value($this->projectType, 'YA-Q')];
        [$doc] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0], [0.0, 0.0]], [['518', 1_000.0, [$this->projectType => $p]], ['518', 500.0, [$this->projectType => $q]]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $q], 2 => [$this->projectType => $p]]);
        $entry = $this->repost($doc, [['518', 'debit', 1_500.0], ['321', 'credit', 1_500.0]]);

        self::assertTrue($saved['restamp']['needs_repost']);
        self::assertEquals([$q => 1000.0, $p => 500.0], $this->totalsBy($entry, $this->projectType));
        self::assertFalse($this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], null)['restamp']['needs_repost']);
    }

    /** Přeúčtovaná vydaná faktura s položkami na různých výnosových účtech: uložení beze změny nic nesundá. */
    public function testRepostedInvoiceWithTwoRevenueAccountsStaysInOrder(): void
    {
        [$doc, $p, $q] = $this->byLines('invoice', 'YB');
        $this->db->pdo()->prepare("UPDATE invoice_items SET revenue_account_code = IF(order_index = 0, '602', '604') WHERE invoice_id = ?")->execute([$doc]);
        $entry = $this->repost($doc, [['311', 'debit', 1_500.0], ['602', 'credit', 1_000.0], ['604', 'credit', 500.0]], 'invoice');

        $saved = $this->dimensions->saveDocument($this->supplierId, 'invoice', $doc, [], null);

        self::assertFalse($saved['restamp']['needs_repost']);
        self::assertEquals([$p => 1000.0, $q => 500.0], $this->totalsBy($entry, $this->projectType));
    }

    /** Zakázka doplněná jedné položce: řádky účtované po položkách se nedělí a střediska jim zůstanou. */
    public function testProjectAddedToOneItemKeepsLinesAndCenters(): void
    {
        $p = $this->value($this->projectType, 'YC-P');
        [$x, $y] = [$this->value($this->centerType, 'YC-X'), $this->value($this->centerType, 'YC-Y')];
        [$doc] = $this->takenOverLines([[1_000.0, 0.0], [500.0, 0.0]], [['518', 1_000.0, [$this->centerType => $x]], ['518', 500.0, [$this->centerType => $y]]]);
        $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p]]);

        $entry = $this->repost($doc, self::byLinesPosting('purchase_invoice'));

        self::assertCount(3, $this->linesOf($entry));
        self::assertEquals([$p => 1000.0, 0 => 500.0], $this->totalsBy($entry, $this->projectType));
        self::assertEquals([$x => 1000.0, $y => 500.0], $this->totalsBy($entry, $this->centerType));
    }

    /** Dvě stejně velké položky sloučené na novém účtu do jednoho řádku: středisko jde za zakázkou. */
    public function testEqualItemsMergedOnOtherAccountKeepCenters(): void
    {
        [$p, $q] = [$this->value($this->projectType, 'YD-P'), $this->value($this->projectType, 'YD-Q')];
        [$x, $y] = [$this->value($this->centerType, 'YD-X'), $this->value($this->centerType, 'YD-Y')];
        [$doc] = $this->takenOverLines([[500.0, 0.0], [500.0, 0.0]], [['518', 500.0, [$this->projectType => $p, $this->centerType => $x]], ['518', 500.0, [$this->projectType => $q, $this->centerType => $y]]]);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $entry = $this->repost($doc, [['501', 'debit', 1_000.0], ['321', 'credit', 1_000.0]]);

        $found = array_values(array_filter($this->dims($entry), fn (array $dims): bool => isset($dims[$this->projectType])));
        self::assertEqualsCanonicalizing([[$p, $x], [$q, $y]], array_map(fn (array $dims): array => [$dims[$this->projectType], $dims[$this->centerType] ?? null], $found));
    }

    #[DataProvider('repostOrders')]
    public function testRepostReservesCenterForSameAccountBeforeMatchingByAmount(int $first, int $second, int $third): void
    {
        [$x, $y] = [$this->value($this->centerType, 'ZA-X'), $this->value($this->centerType, 'ZA-Y')];
        [$doc] = $this->takenOverLines([[100.0, 0.0], [200.0, 0.0]], [['501', 100.0, [$this->centerType => $x]], ['511', 200.0, [$this->centerType => $y]]]);
        $rows = [['501', 'debit', 150.0], ['518', 'debit', 100.0], ['512', 'debit', 50.0]];

        $entry = $this->repost($doc, [$rows[$first], $rows[$second], $rows[$third], ['321', 'credit', 300.0]]);

        $dims = $this->dims($entry);
        $centers = [];
        foreach ($this->linesOf($entry) as $id => $line) {
            if ($line['side'] === 'debit') $centers[$line['account_code']] = $dims[$id][$this->centerType] ?? null;
        }
        self::assertEquals(['501' => $x, '518' => null, '512' => null], $centers);
    }

    public static function repostOrders(): array
    {
        return [[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]];
    }

    public function testRepostDoesNotGuessWhichOtherAccountTakesCenterOfEqualAmount(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'ZB-X'), $this->value($this->centerType, 'ZB-Y')];
        [$doc] = $this->takenOverLines([[100.0, 0.0], [200.0, 0.0]], [['501', 100.0, [$this->centerType => $x]], ['511', 200.0, [$this->centerType => $y]]]);

        $entry = $this->repost($doc, [['518', 'debit', 100.0], ['512', 'debit', 100.0], ['511', 'debit', 100.0], ['321', 'credit', 300.0]]);

        self::assertEquals([0 => 200.0, $y => 100.0], $this->totalsBy($entry, $this->centerType));
    }

    public function testRepostDoesNotGuessCenterWhenOnlyOneOfTwoEqualRowsStays(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'ZD-X'), $this->value($this->centerType, 'ZD-Y')];
        [$doc] = $this->takenOverLines([[100.0, 0.0], [100.0, 0.0]], [['501', 100.0, [$this->centerType => $x]], ['501', 100.0, [$this->centerType => $y]]]);

        $entry = $this->repost($doc, [['501', 'debit', 100.0], ['518', 'debit', 60.0], ['512', 'debit', 40.0], ['321', 'credit', 200.0]]);

        self::assertEquals([0 => 200.0], $this->totalsBy($entry, $this->centerType));
    }

    public function testRepostReservesAllPartsOfSplitBeforeMatchingByAmount(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'ZC-X'), $this->value($this->centerType, 'ZC-Y')];
        [$doc] = $this->takenOverLines([[100.0, 0.0], [200.0, 0.0]], [['501', 100.0, [$this->centerType => $x]], ['511', 200.0, [$this->centerType => $y]]]);

        $entry = $this->repost($doc, [['501', 'debit', 60.0], ['518', 'debit', 100.0], ['501', 'debit', 40.0], ['512', 'debit', 100.0], ['321', 'credit', 300.0]]);

        self::assertEquals([$x => 100.0, 0 => 200.0], $this->totalsBy($entry, $this->centerType));
    }

    /** Vyměněný řádek přebírá jen od řádku, který nahrazuje, a pomocné klíče nejdou do auditního záznamu. */
    public function testReplacedLineTakesOnlyFromRemovedLine(): void
    {
        [$x, $y] = [$this->value($this->centerType, 'YE-X'), $this->value($this->centerType, 'YE-Y')];
        [$doc] = $this->takenOverLines([[500.0, 0.0], [500.0, 0.0]], [['518', 500.0, [$this->centerType => $x]], ['518', 500.0, [$this->centerType => $y]]]);
        $entry = $this->repost($doc, [['518', 'debit', 500.0], ['518', 'debit', 500.0], ['321', 'credit', 1_000.0]]);
        $removed = array_find_key($this->dims($entry), fn (array $dims): bool => ($dims[$this->centerType] ?? null) === $y);
        $version = (int) $this->db->pdo()->query('SELECT row_version FROM journal_entries WHERE id = ' . $entry)->fetchColumn();

        $this->posting->replaceEntryLines($this->supplierId, 'purchase_invoice', $doc, $version, [$removed],
            self::lines([['518', 'debit', 300.0], ['518', 'debit', 200.0]]), ['user_id' => $this->userId]);

        self::assertEquals([$x => 500.0, $y => 500.0], $this->totalsBy($entry, $this->centerType));
        $log = (string) $this->db->pdo()->query("SELECT payload FROM activity_log WHERE action = 'accounting.posted' AND entity_id = {$entry} ORDER BY id DESC LIMIT 1")->fetchColumn();
        self::assertStringContainsString('"partial"', $log);
        foreach (['split_siblings', 'current_dimensions', 'dimension_carry_lines', 'posted_line'] as $key) self::assertStringNotContainsString($key, $log);
    }

    /** Položka bez zakázky je taky položka: její středisko nepřejde na řádek zakázky ani naopak. */
    #[DataProvider('amountsWithoutProject')]
    public function testItemWithoutProjectKeepsItsOwnCenter(int $first, int $second): void
    {
        [$doc, $p, , $x, $y] = $this->byLines('invoice', 'ZR', false);
        $this->invoiceItems($doc, [$first, $second]);

        $entry = $this->repost($doc, [['311', 'debit', $first + $second], ['602', 'credit', $first + $second]], 'invoice');

        self::assertEquals([$x => (float) $first, $y => (float) $second], $this->totalsBy($entry, $this->centerType));
        self::assertEquals([$p => (float) $first, 0 => (float) $second], $this->totalsBy($entry, $this->projectType));
    }

    /** @return array<string,array{0:int,1:int}> */
    public static function amountsWithoutProject(): array
    {
        return ['jiné částky' => [600, 400], 'částka shodná s cizím řádkem' => [500, 600]];
    }

    /** Dvě stejně velké položky přeúčtované na jiný účet si nechají svou zakázku i středisko. */
    #[DataProvider('movedAccounts')]
    public function testEqualLinesMovedToOtherAccountKeepTheirItems(string $first, string $second): void
    {
        [$p, $q] = [$this->value($this->projectType, 'ZS-P'), $this->value($this->projectType, 'ZS-Q')];
        [$x, $y] = [$this->value($this->centerType, 'ZS-X'), $this->value($this->centerType, 'ZS-Y')];
        $doc = $this->purchase('MOV-' . uniqid(), [[500.00, 0.0], [500.00, 0.0]]);
        $entries = [];
        foreach ([[$p, $x], [$q, $y]] as [$project, $center]) {
            $entries[] = $entry = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines([['518', 'debit', 500.0], ['321', 'credit', 500.0]]),
                ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
            $this->stampLines($entry, [$this->projectType => $project, $this->centerType => $center]);
        }
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, $entries);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [], [1 => [$this->projectType => $p], 2 => [$this->projectType => $q]]);

        $entry = $this->repost($doc, [[$first, 'debit', 500.0], [$second, 'debit', 500.0], ['321', 'credit', 1_000.0]]);

        $found = [];
        $dims = $this->dims($entry);
        foreach ($this->linesOf($entry) as $id => $line) if ($line['side'] === 'debit') $found[] = [$line['account_code'], $dims[$id][$this->projectType] ?? null, $dims[$id][$this->centerType] ?? null];
        self::assertSame([[$first, $p, $x], [$second, $q, $y]], $found);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function movedAccounts(): array
    {
        return ['obě položky' => ['501', '501'], 'jen první' => ['501', '518']];
    }

    /** Činnost účtotvorná a odvozená: po výměně střediska ji může dát i pravidlo, přeúčtování je pořád potřeba. */
    public function testReplacedSourceFallingBackToRuleNeedsRepost(): void
    {
        [$doc, $entries, $activity, $main, $economic, , $b] = $this->drivingActivity('ZT');
        (new DimensionImplicationService($this->db))->set($this->supplierId, $b, null, $this->userId);
        (new DimensionRuleRepository($this->db))->create($this->supplierId, ['dimension_type_id' => $activity, 'account_mask' => '5', 'enforcement' => 'none', 'default_value_id' => $economic,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);

        self::assertTrue($result['restamp']['account_change']);
        self::assertSame($main, $this->expenseDims($entries[1])[$activity] ?? null);
    }

    /** Vrácení akce, jejíž snímek původ hodnot ještě neobsahoval, neudělá z výchozí hodnoty ruční. */
    public function testRestoreOfSnapshotWithoutOriginsDoesNotInventManualValue(): void
    {
        [$a, $c] = [$this->value($this->centerType, 'ZU-A'), $this->value($this->centerType, 'ZU-C')];
        [$doc] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        $entry = $this->repost($doc, [['518', 'debit', 1_000.0], ['501', 'debit', 500.0], ['321', 'credit', 1_500.0]]);
        foreach (array_keys($this->linesOf($entry)) as $line) {
            $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $a], [$this->centerType => ['origin' => 'entity_default', 'ref' => 'client:1']]);
        }
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, [['type_id' => $this->centerType, 'mode' => 'set', 'value_id' => $c]], 'document', false);
        $before = array_map(static fn (array $row): array => array_diff_key($row, ['origins' => 1, 'split_origins' => 1]), $done['before']);

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $before, $done['fingerprint_after']);

        foreach ($this->dims($entry) as $dims) self::assertSame([$this->centerType => $a], $dims);
        foreach ($this->assignments->entryLineOrigins($this->supplierId, $entry) as $origins) self::assertNotSame('explicit', $origins[$this->centerType]['origin']);
    }

    /** Výměna řádků zúčtování zálohy nechá novému řádku středisko, které doklad neukazuje. */
    public function testReplacedEntryLineKeepsCarriedCenter(): void
    {
        $x = $this->value($this->centerType, 'ZV-X');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]]);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $x]);
        $entry = $this->repost($doc, [['518', 'debit', 1_500.0], ['321', 'credit', 1_500.0]]);
        $payable = array_find_key($this->linesOf($entry), static fn (array $l): bool => $l['side'] === 'credit');
        $version = (int) $this->db->pdo()->query('SELECT row_version FROM journal_entries WHERE id = ' . $entry)->fetchColumn();

        $this->posting->replaceEntryLines($this->supplierId, 'purchase_invoice', $doc, $version, [$payable],
            self::lines([['321', 'credit', 900.0], ['321', 'credit', 600.0]]), ['user_id' => $this->userId]);

        self::assertCount(3, $this->linesOf($entry));
        foreach ($this->dims($entry) as $dims) self::assertSame([$this->centerType => $x], $dims);
    }

    /** Převod rozpisu POHODY: zápis bez hodnoty v uzavřeném období neblokuje doklad, který skupinu nemá. */
    public function testSplitImportIgnoresValuelessEntryOfUngroupedDocument(): void
    {
        $a = $this->value($this->centerType, 'ZW-A');
        $doc = $this->purchase('IMS-' . uniqid(), [[1_000.00, 210.00]]);
        $first = $this->postPurchase($doc);
        $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $this->posting->reverse($this->supplierId, $first, ['entry_date' => (self::YEAR + 1) . '-01-10', 'posted_by' => $this->userId]);
        $second = $this->posting->postDocument($this->supplierId, 'purchase_invoice', $doc, $this->posting->buildFromPurchaseInvoice($this->supplierId, $doc),
            ['entry_date' => (self::YEAR + 1) . '-01-10', 'posted_by' => $this->userId]);
        $this->stampLines($second, [$this->centerType => $a]);
        $this->periods->setStatus($this->periodId, $this->supplierId, 'closed');

        $this->importHeaders('pohoda_split');

        self::assertSame([$this->centerType => $a], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function cancelledGroups(): array
    {
        return [
            'přijatá, první zápis přímý' => ['purchase_invoice', true], 'přijatá, jen vlastněné zápisy' => ['purchase_invoice', false],
            'vydaná, první zápis přímý' => ['invoice', true], 'vydaná, jen vlastněné zápisy' => ['invoice', false],
        ];
    }

    /** Stornovaný doklad se skupinou zápisů: dimenze dostane každý zápis skupiny i jeho protizápis. */
    #[DataProvider('cancelledGroups')]
    public function testCancelledGroupCarriesDimensionsToEveryPair(string $type, bool $direct): void
    {
        $a = $this->value($this->projectType, 'CG-A');
        $b = $this->value($this->projectType, 'CG-B');
        $legacy = $this->value($this->centerType, 'CG-L');
        [$doc, $entries] = $this->group($type, $direct);
        $this->stampLines($entries[1], [$this->centerType => $legacy]);
        $reversals = $this->cancelGroup($type, $doc);
        self::assertSame($entries, array_keys($reversals));

        foreach ([$a, $b] as $value) {
            $preview = $this->dimensions->previewDocument($this->supplierId, $type, $doc, [$this->projectType => $value], null);
            $saved = $this->dimensions->saveDocument($this->supplierId, $type, $doc, [$this->projectType => $value], null);
            self::assertSame(8, $saved['restamp']['lines']);
            self::assertCount(8, $preview['lines']);
            foreach ($reversals as $entry => $reversal) {
                $expected = [$this->projectType => $value] + ($entry === $entries[1] ? [$this->centerType => $legacy] : []);
                foreach ([$entry, $reversal] as $id) foreach ($this->dims($id) as $dims) self::assertEquals($expected, $dims, 'Zápis #' . $id);
            }
        }
        $this->dimensions->saveDocument($this->supplierId, $type, $doc, [], null);
        foreach ($reversals as $entry => $reversal) {
            foreach ([$entry, $reversal] as $id) foreach ($this->dims($id) as $dims) self::assertSame($entry === $entries[1] ? [$this->centerType => $legacy] : [], $dims);
        }
    }

    /** Hromadná akce nad stornovanou skupinou: snímek nese všechny zápisy a vrácení je obnoví přesně. */
    public function testBulkActionOnCancelledGroupIsRestoredExactly(): void
    {
        $a = $this->value($this->projectType, 'CB-A');
        $legacy = $this->value($this->projectType, 'CB-L');
        [$doc, $entries] = $this->group('purchase_invoice', false);
        $this->stampLines($entries[1], [$this->projectType => $legacy]);
        $reversals = $this->cancelGroup('purchase_invoice', $doc);
        $all = [...$entries, ...array_values($reversals)];
        $before = array_map($this->dims(...), $all);
        $change = [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $a]];

        $dry = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, $change, 'document', true);
        self::assertCount(8, array_filter($dry['after'], static fn (array $r): bool => $r['kind'] === 'line'));
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, $change, 'document', false, $dry['fingerprint_before']);
        self::assertSame($dry['fingerprint_after'], $done['fingerprint_after']);
        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $done['before'], $done['fingerprint_after']);

        self::assertSame($before, array_map($this->dims(...), $all));
    }

    /** Účtotvorná dimenze by na stornované skupině chtěla jiný účet: uložení se odmítne celé. */
    public function testCancelledGroupRefusesAccountChange(): void
    {
        $driving = $this->drivingValue('CGD', '501.901');
        [$doc, $entries] = $this->group('purchase_invoice', false);
        $this->cancelGroup('purchase_invoice', $doc);

        try {
            $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $driving], null);
            self::fail('Stornovaný doklad přeúčtovat nejde.');
        } catch (DimensionException $e) {
            self::assertSame('cancelled_document_repost', $e->errorCode);
            self::assertStringContainsString('#' . $entries[1], $e->getMessage());
            self::assertStringNotContainsString('v účetním deníku', $e->getMessage(), 'Deník by stejnou hodnotu odmítl taky.');
        }
        foreach ($entries as $entry) foreach ($this->dims($entry) as $dims) self::assertSame([], $dims);
    }

    /** Brání-li jediný protizápis skupiny, hláška jmenuje jen jeho pár. */
    public function testRefusalOfCancelledGroupNamesOnlyBlockingPair(): void
    {
        $a = $this->value($this->projectType, 'ONE');
        [$doc, $entries] = $this->group('purchase_invoice', false);
        $next = $this->periods->create($this->supplierId, self::YEAR + 1, (self::YEAR + 1) . '-01-01', (self::YEAR + 1) . '-12-31');
        $first = $this->posting->reverse($this->supplierId, $entries[0], ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        $second = $this->posting->reverse($this->supplierId, $entries[1], ['user_id' => $this->userId, 'posted_by' => $this->userId, 'entry_date' => (self::YEAR + 1) . '-01-10']);
        $this->db->pdo()->exec("UPDATE purchase_invoices SET status = 'cancelled' WHERE id = {$doc}");
        $this->periods->setStatus($next, $this->supplierId, 'closed');

        try {
            $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);
            self::fail('Protizápis leží v uzavřeném období.');
        } catch (DimensionException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertStringEndsWith('Zápis: #' . $entries[1] . ', #' . $second, $e->getMessage());
            self::assertStringNotContainsString('#' . $first, $e->getMessage());
        }
    }

    /** Storno dvojic vlastněného zápisu bez nové dvojice nese dimenze dokladu jako zápis sám. */
    public function testReversedPairsOfOwnedEntryFollowDocument(): void
    {
        $a = $this->value($this->projectType, 'RP-A');
        $doc = $this->purchase('RP-' . uniqid(), [[1_000.00, 0.00]]);
        $entry = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines([
            ['518', 'debit', 400.0], ['321', 'credit', 400.0], ['518', 'debit', 350.0], ['321', 'credit', 350.0], ['518', 'debit', 250.0], ['321', 'credit', 250.0],
        ]), ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = FLOOR(line_no / 2) + 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $entry]);
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, [$entry]);
        $reversal = $this->service(\MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService::class)
            ->reversePairs($this->supplierId, $entry, [2, 3], ['user_id' => $this->userId, 'posted_by' => $this->userId]);

        $saved = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->projectType => $a], null);

        self::assertSame(10, $saved['restamp']['lines']);
        foreach ([$entry, $reversal] as $id) foreach ($this->dims($id) as $dims) self::assertSame([$this->projectType => $a], $dims);
    }

    /** @return array<string,array{0:bool}> */
    public static function olderSnapshots(): array
    {
        return ['jen přímé zápisy' => [false], 'i vlastněné zápisy' => [true]];
    }

    /** Akci z doby, kdy snímek nenesl opravné zápisy (nebo ani vlastněné zápisy skupiny), jde vrátit. */
    #[DataProvider('olderSnapshots')]
    public function testOlderSnapshotShapesOfGroupWithCorrectionAreRestorable(bool $withOwned): void
    {
        $a = $this->value($this->projectType, 'OS-A');
        [$doc, $entries] = $this->group('purchase_invoice', true);
        $entries[1] = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines([
            ['518', 'debit', 400.0], ['321', 'credit', 400.0], ['518', 'debit', 350.0], ['321', 'credit', 350.0],
        ]), ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, [$entries[1]]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET pair_no = FLOOR(line_no / 2) + 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplierId, $entries[1]]);
        $reversal = $this->service(\MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService::class)
            ->reversePairs($this->supplierId, $entries[1], [1], ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        $change = [['type_id' => $this->projectType, 'mode' => 'set', 'value_id' => $a]];
        $done = $this->dimensions->bulkPatchDocument($this->supplierId, 'purchase_invoice', $doc, $change, 'document', false);
        $owned = array_filter(array_keys((new DocumentPostingGroup($this->db))->sourceEntries($this->supplierId, 'purchase_invoice', $doc, liveOnly: true)), static fn (int $id): bool => $id !== $entries[0]);
        $known = array_keys($this->linesOf($entries[0]));
        foreach ($withOwned ? $owned : [] as $id) array_push($known, ...array_keys($this->linesOf($id)));
        $older = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => $r['kind'] !== 'line' || in_array($r['line_id'], $known, true)));
        self::assertNotCount(count($done['after']), $older($done['after']));

        $this->dimensions->bulkRestoreDocument($this->supplierId, 'purchase_invoice', $doc, $older($done['before']), DimensionService::snapshotFingerprint($older($done['after'])));

        self::assertSame([], $this->assignments->documentDimensions($this->supplierId, 'purchase_invoice', $doc)['header']);
        foreach ($this->dims($entries[0]) as $dims) self::assertSame([], $dims);
        self::assertSame(array_slice(array_values($this->dims($entries[1])), 0, 2), array_values($this->dims($reversal)), 'Storno dvojice nese totéž co dvojice.');
        if ($withOwned) foreach ([$entries[1], $reversal] as $id) foreach ($this->dims($id) as $dims) self::assertSame([], $dims);
    }

    /** Zruší doklad a stornuje všechny jeho zápisy. @return array<int,int> zápis => protizápis */
    private function cancelGroup(string $type, int $doc): array
    {
        $reversals = $this->posting->reverseDocument($this->supplierId, $type, $doc, ['user_id' => $this->userId, 'posted_by' => $this->userId]);
        ksort($reversals);
        $this->db->pdo()->exec('UPDATE ' . ($type === 'invoice' ? 'invoices' : 'purchase_invoices') . " SET status = 'cancelled' WHERE id = {$doc}");
        return $reversals;
    }

    /** @return array<string,array{0:string}> */
    public static function documentTypes(): array
    {
        return ['vydaná faktura' => ['invoice'], 'přijatá faktura' => ['purchase_invoice']];
    }

    /** @return array<int,float> hodnota typu (0 = žádná) => součet nákladových a výnosových řádků */
    private function totalsBy(int $entry, int $typeId): array
    {
        $out = [];
        $dims = $this->dims($entry);
        foreach ($this->linesOf($entry) as $id => $line) {
            if (!in_array($line['account_code'][0], ['5', '6'], true)) continue;
            $key = $dims[$id][$typeId] ?? 0;
            $out[$key] = round(($out[$key] ?? 0.0) + (float) $line['amount'], 2);
        }
        return $out;
    }

    /** @return list<array{0:string,1:string,2:float}> */
    private static function byLinesPosting(string $type): array
    {
        return $type === 'invoice'
            ? [['311', 'debit', 1_500.0], ['602', 'credit', 1_000.0], ['602', 'credit', 500.0]]
            : [['518', 'debit', 1_000.0], ['518', 'debit', 500.0], ['321', 'credit', 1_500.0]];
    }

    /**
     * Přijatá faktura převzatá po řádcích, každý řádek vlastním zápisem.
     *
     * @param list<array{0:float,1:float}> $items základ a DPH položek
     * @param list<array{0:string,1:float,2:array<int,int>}> $posting účet, částka (záporná = strana Dal) a dimenze řádku
     * @return array{0:int, 1:list<int>}
     */
    private function takenOverLines(array $items, array $posting): array
    {
        $doc = $this->purchase('TOL-' . uniqid(), $items);
        $entries = [];
        foreach ($posting as [$account, $amount, $dims]) {
            $entries[] = $entry = $this->posting->postDocument($this->supplierId, 'manual', null, self::lines($amount > 0
                ? [[$account, 'debit', $amount], ['321', 'credit', $amount]] : [['321', 'debit', -$amount], [$account, 'credit', -$amount]]),
                ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
            if ($dims !== []) $this->stampLines($entry, $dims);
        }
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, $entries);
        return [$doc, $entries];
    }

    /** @return array{0:int,1:int,2:int,3:int,4:int} */
    private function invoiceByLines(string $code): array
    {
        return $this->byLines('invoice', $code);
    }

    /**
     * Převzatý doklad účtovaný po položkách: 1000 (P, X) a 500 (Q nebo bez zakázky, Y) na témž účtu.
     *
     * @return array{0:int,1:int,2:int,3:int,4:int} doklad, P, Q, X, Y
     */
    private function byLines(string $type, string $code, bool $secondProject = true): array
    {
        [$p, $q] = [$this->value($this->projectType, $code . '-P'), $this->value($this->projectType, $code . '-Q')];
        [$x, $y] = [$this->value($this->centerType, $code . '-X'), $this->value($this->centerType, $code . '-Y')];
        [$doc, $entries] = $this->group($type, true, [[1_000.00, 0.0], [500.00, 0.0]], '518', '518');
        if ($type === 'invoice') {
            $this->invoiceItems($doc, [1000, 500]);
            $this->db->pdo()->prepare("UPDATE journal_entry_lines SET account_id = (SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '602') WHERE entry_id = ? AND side = 'credit'")
                ->execute([$this->supplierId, $entries[1]]);
        }
        $second = $secondProject ? [$this->projectType => $q] : [];
        $this->assignments->replaceDocumentDimensions($this->supplierId, $type, $doc, [], array_filter([1 => [$this->projectType => $p], 2 => $second]));
        $this->stampLines($entries[0], [$this->projectType => $p, $this->centerType => $x]);
        $this->stampLines($entries[1], $second + [$this->centerType => $y]);
        return [$doc, $p, $q, $x, $y];
    }

    /** @return array{0:int,1:list<int>,2:int,3:int,4:int,5:int,6:int} doklad, zápisy, typ Činnost, hlavní, hospodářská, středisko dokladu, druhé středisko */
    private function drivingActivity(string $code): array
    {
        $this->drivingValue($code . '-0', '501.100');
        $this->drivingValue($code . '-1', '501.200');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], '518', '501.100');
        // Rámec 504 až po zaúčtování: převzatý zápis Činnost ještě mít nemusel.
        $this->db->pdo()->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '2026-01-01', 'cz_504')")
            ->execute([$this->supplierId]);
        $catalog = $this->dimensions->ensureSystemDimensions($this->supplierId, $this->userId);
        $activity = (int) $catalog['activity']['id'];
        $main = (int) $catalog['activity']['values']['main'];
        $economic = (int) $catalog['activity']['values']['economic'];
        $this->dimensions->updateType($this->supplierId, $this->centerType, ['drives_accounts' => false]);
        $this->dimensions->updateType($this->supplierId, $activity, ['drives_accounts' => true]);
        $map = new DimensionAccountMapService($this->db);
        foreach ([$main => '501.100', $economic => '501.200'] as $value => $analytic) {
            $map->saveForValue($this->supplierId, $value, [['synthetic_code' => '501', 'analytic_code' => $analytic]], $this->userId);
        }
        [$a, $b] = [$this->value($this->centerType, $code . '-A'), $this->value($this->centerType, $code . '-B')];
        $implications = new DimensionImplicationService($this->db);
        $implications->set($this->supplierId, $a, $main, $this->userId);
        $implications->set($this->supplierId, $b, $economic, $this->userId);
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], []);
        foreach ($entries as $entry) {
            foreach (array_keys($this->linesOf($entry)) as $line) {
                $this->assignments->replaceLineDimensions($this->supplierId, $line, [$this->centerType => $a, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $a]]);
            }
        }

        return [$doc, $entries, $activity, $main, $economic, $a, $b];
    }

    /** @param list<int> $amounts */
    private function invoiceItems(int $doc, array $amounts): void
    {
        $this->db->pdo()->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$doc]);
        $item = $this->db->pdo()->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
            total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Položka", 1, "ks", ?, ?, 0, ?, 0, ?, ?)');
        foreach ($amounts as $i => $amount) $item->execute([$doc, $amount, $this->vatRateId, $amount, $amount, $i]);
    }

    // ── pomocné ──────────────────────────────────────────────────────────────

    /**
     * Doklad účtovaný dvěma zápisy jako z převodu; `$direct` = první nese zdroj dokladu.
     *
     * @param list<array{0:float,1:float}> $items
     * @return array{0:int, 1:list<int>}
     */
    private function group(string $type, bool $direct, array $items = [[1_000.00, 210.00]], string $first = '518', string $second = '501'): array
    {
        $doc = $type === 'invoice' ? $this->invoice() : $this->purchase('GRP-' . uniqid(), $items);
        if ($type === 'invoice') [$first, $second] = ['602', '604'];
        $entries = [];
        foreach ([[$first, 1_000.00], [$second, 500.00]] as $i => [$account, $amount]) {
            [$debit, $credit] = $type === 'invoice' ? ['311', $account] : [$account, '321'];
            $entries[] = $this->posting->postDocument($this->supplierId, 'manual', null, [
                ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
                ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
            ], ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
        }
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, $type, $doc, $entries);
        if ($direct) {
            $this->db->pdo()->prepare('UPDATE journal_entries SET source_type = ?, source_id = ? WHERE id = ?')->execute([$type, $doc, $entries[0]]);
        }
        return [$doc, $entries];
    }

    /** Krok převodu, který z řádků deníku odvozuje hlavičky dokladů. */
    private function importHeaders(string $importer): void
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $context = function (string $class): object {
            $reflection = new \ReflectionClass($class);
            $ctx = $reflection->newInstanceWithoutConstructor();
            $reflection->getProperty('supplierId')->setValue($ctx, $this->supplierId);
            $reflection->getProperty('protocol')->setValue($ctx, new ImportProtocol('import'));
            return $ctx;
        };
        if ($importer === 'pohoda_center') {
            (new \ReflectionMethod(CostCenterImporter::class, 'stampDocuments'))
                ->invoke($container->get(CostCenterImporter::class), $this->supplierId, $this->centerType, [$this->periodId]);
        } elseif ($importer === 'pohoda_split') {
            $locked = ['entries' => [], 'documents' => []];
            (new \ReflectionMethod(PohodaSplitDimension::class, 'stampJournalDocuments'))
                ->invokeArgs($container->get(PohodaSplitDimension::class), [$context(PohodaContext::class), 'dimensions', 'split', $this->centerType, &$locked]);
        } else {
            $ids = $this->db->pdo()->query('SELECT id FROM journal_entries WHERE supplier_id = ' . $this->supplierId)->fetchAll(PDO::FETCH_COLUMN);
            $entries = (new DimensionPeriodGuard($this->db))->lockEntries($this->supplierId, array_map('intval', $ids));
            (new \ReflectionMethod(DimensionImporter::class, 'stampDocuments'))
                ->invoke($container->get(DimensionImporter::class), $context(ImportContext::class), [$this->centerType], $entries);
        }
    }

    /** Hodnota účtotvorného střediska s vlastní analytikou účtu 501. */
    private function drivingValue(string $code, string $analytic): int
    {
        $pdo = $this->db->pdo();
        $this->dimensions->updateType($this->supplierId, $this->centerType, ['drives_accounts' => true]);
        $pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
            SELECT supplier_id, ?, 'Analytika', account_type, normal_side, 0, id, 1, tax_deductibility FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '501'
            ON DUPLICATE KEY UPDATE is_active = 1")->execute([$analytic, $this->supplierId]);
        $value = $this->value($this->centerType, $code);
        (new DimensionAccountMapService($this->db))->saveForValue($this->supplierId, $value, [['synthetic_code' => '501', 'analytic_code' => $analytic]], $this->userId);
        return $value;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        return $container->get($class);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines účet, strana, částka */
    private static function lines(array $lines): array
    {
        return array_map(static fn (array $l): array => ['account_code' => $l[0], 'side' => $l[1], 'amount' => $l[2]], $lines);
    }

    /** @param list<array{0:string,1:string,2:float}> $lines */
    private function repost(int $doc, array $lines, string $type = 'purchase_invoice'): int
    {
        return (int) $this->service(DocumentRepostService::class)->repost($this->supplierId, $type, $doc, self::lines($lines),
            ['posted_by' => $this->userId, 'user_id' => $this->userId])['entry_id'];
    }

    /** Hodnota střediska navázaná na číselník středisek (sloupec cost_center řádku). */
    private function linkedCenter(string $code): int
    {
        $value = $this->value($this->centerType, $code);
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO cost_centers (supplier_id, code, name) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)')->execute([$this->supplierId, $code, $code]);
        $pdo->prepare('UPDATE dimension_values SET cost_center_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $value]);
        return $value;
    }

    private function lockUntil(string $date): void
    {
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?) ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')
            ->execute([$this->supplierId, $date]);
    }

    private function inheritedDefault(string $source, int $doc, int $value): void
    {
        $pdo = $this->db->pdo();
        $entity = (int) $pdo->query('SELECT vendor_id FROM purchase_invoices WHERE id = ' . $doc)->fetchColumn();
        if ($source === 'project') {
            $pdo->prepare('INSERT INTO projects (client_id, name, currency_id) VALUES (?, "Zakázka výchozí", ?)')->execute([$entity, $this->currencyId]);
            $entity = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE purchase_invoices SET project_id = ? WHERE id = ?')->execute([$entity, $doc]);
        } elseif ($source === 'product') {
            $pdo->prepare('INSERT INTO stock_items (supplier_id, sku, name) VALUES (?, ?, "Produkt")')->execute([$this->supplierId, uniqid('P')]);
            $entity = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE purchase_invoice_items SET stock_item_id = ? WHERE purchase_invoice_id = ?')->execute([$entity, $doc]);
        }
        (new DimensionDefaultRepository($this->db))->replace($this->supplierId, $source, $entity, [$this->centerType => $value]);
    }

    /** @return array{0:int, 1:list<int>} */
    private function single(): array
    {
        $doc = $this->purchase('ONE-' . uniqid(), [[1_000.00, 210.00]]);
        $entry = $this->postPurchase($doc);
        (new DocumentPostingGroup($this->db))->attach($this->supplierId, 'purchase_invoice', $doc, [$entry]);
        return [$doc, [$entry]];
    }

    /** @param array<int,int> $dims */
    private function stampLines(int $entry, array $dims): void
    {
        foreach (array_keys($this->linesOf($entry)) as $line) $this->assignments->replaceLineDimensions($this->supplierId, $line, $dims);
    }

    /** @return array<int,array<int,int>> všechny řádky zápisu => dimenze */
    private function dims(int $entry): array
    {
        $dims = $this->assignments->entryLineDimensions($this->supplierId, $entry);
        $out = [];
        foreach (array_keys($this->linesOf($entry)) as $line) $out[$line] = $dims[$line] ?? [];
        return $out;
    }

    /** @return array<int,int> */
    private function expenseDims(int $entry): array
    {
        $dims = $this->dims($entry);
        foreach ($this->linesOf($entry) as $id => $line) {
            if (str_starts_with((string) $line['account_code'], '5')) return $dims[$id];
        }
        self::fail('Zápis nemá nákladový řádek.');
    }

    private function invoice(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Odběratel skupiny", "Test 1", "Praha", "11000", ?, "odberatel@example.invalid", "cs", ?, 1, 0)'
        )->execute([$this->supplierId, $this->czId, $this->currencyId]);
        $client = (int) $pdo->lastInsertId();
        $date = self::YEAR . '-06-15';
        $pdo->prepare(
            'INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date, currency_id, reverse_charge,
                total_without_vat, total_vat, total_with_vat, paid_total, status, vat_classification_code, created_by)
             VALUES (?, ?, "invoice", ?, ?, ?, ?, ?, 0, 1500, 0, 1500, 0, "sent", "1", ?)'
        )->execute([$this->supplierId, substr(uniqid('G'), 0, 14), $client, $date, $date, $date, $this->currencyId, $this->userId]);
        return (int) $pdo->lastInsertId();
    }

    /** @return array<int,array<string,mixed>> */
    private function linesOf(int $entryId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id, l.line_no, l.account_id, a.account_code, l.side, l.amount, l.currency_code, l.cost_center, l.project_id
               FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.supplier_id = ? AND l.entry_id = ? ORDER BY l.line_no, l.id'
        );
        $stmt->execute([$this->supplierId, $entryId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = $row;
        }
        return $out;
    }

    private function value(int $typeId, string $code): int
    {
        return (int) $this->dimensions->createValue($this->supplierId, $typeId, ['code' => $code, 'name' => 'Hodnota ' . $code])['id'];
    }

    private function postPurchase(int $purchaseId): int
    {
        return $this->posting->postDocument(
            $this->supplierId,
            'purchase_invoice',
            $purchaseId,
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $purchaseId),
            ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId],
        );
    }

    /** @param list<array{0:float,1:float}> $items základ a DPH položek */
    private function purchase(string $number, array $items): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, dic, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, "Test 1", "Praha", "11000", ?, "CZ12345678", "dodavatel@example.invalid", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, 'Dodavatel ' . $number, $this->czId, $this->currencyId]);
        $vendorId = (int) $pdo->lastInsertId();
        $base = array_sum(array_column($items, 0));
        $vat = array_sum(array_column($items, 1));
        $issue = self::YEAR . '-06-15';
        $pdo->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date, due_date,
                 received_at, currency_id, reverse_charge, vendor_snapshot, total_without_vat, total_vat,
                 total_with_vat, status, vat_classification_code, vat_deduction, created_by)
             VALUES (?, ?, ?, "invoice", ?, ?, ?, ?, ?, 0, "{}", ?, ?, ?, "received", "40", "full", ?)'
        )->execute([
            $this->supplierId, $vendorId, $number, $issue, $issue, $issue, $issue, $this->currencyId,
            $base, $vat, $base + $vat, $this->userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        foreach ($items as $i => [$itemBase, $itemVat]) {
            $pdo->prepare(
                "INSERT INTO purchase_invoice_items
                    (purchase_invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id,
                     vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
                 VALUES (?, 'Položka', 1, 'ks', ?, ?, 21.00, ?, ?, ?, ?)"
            )->execute([$id, $itemBase, $this->vatRateId, $itemBase, $itemVat, $itemBase + $itemVat, $i]);
        }
        return $id;
    }
}
