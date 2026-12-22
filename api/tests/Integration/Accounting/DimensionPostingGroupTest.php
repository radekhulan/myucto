<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\DimensionAccountMapService;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Accounting\Dimension\DimensionRuleService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Migration\MoneyS3\DimensionImporter;
use MyInvoice\Service\Migration\MoneyS3\ImportContext;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;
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
        self::assertSame($entries, array_keys($locked), 'Pojistky alokací, předpisů a J6 chrání i vlastněné zápisy.');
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

    public function testAccountDrivingDimensionOfOwnedEntryNeedsRepost(): void
    {
        $a = $this->drivingValue('D-A', '501.100');
        $b = $this->drivingValue('D-B', '501.200');
        [$doc, $entries] = $this->group('purchase_invoice', true, [[1_500.00, 0.0]], '518', '501.100');
        $this->assignments->replaceDocumentDimensions($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $a], []);
        foreach ($entries as $entry) $this->stampLines($entry, [$this->centerType => $a]);

        $preview = $this->dimensions->previewDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);
        $result = $this->dimensions->saveDocument($this->supplierId, 'purchase_invoice', $doc, [$this->centerType => $b], null);

        self::assertTrue($result['restamp']['needs_repost']);
        self::assertTrue($result['restamp']['account_change']);
        self::assertTrue($preview['restamp']['account_change'], 'Náhled hlásí totéž co uložení.');
        self::assertSame($a, $this->expenseDims($entries[1])[$this->centerType] ?? null, 'Řádek na analytice staré hodnoty se potichu nepřerazítkuje.');
        self::assertSame($b, $this->expenseDims($entries[0])[$this->centerType] ?? null);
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
