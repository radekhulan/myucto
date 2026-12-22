<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Změna dimenzí stornovaného dokladu v období s potvrzeným posouzením J6 se chová
 * stejně jako změna živého dokladu: uložení projde a posouzení zastará (uzávěrka
 * vyžaduje nové potvrzení). Stornovaný pár přitom nese na obou zápisech stejnou
 * buňku, takže se v podkladu vyruší.
 */
#[Group('integration')]
final class DimensionCancelledDocumentJ6Test extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private DimensionService $dimensions;
    private DimensionAssignmentRepository $assignments;
    private PostingService $posting;
    private NonprofitTaxAssessmentService $service;
    private NonprofitTaxAssessmentGuard $guard;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $client;
    /** @var array<string,mixed> */
    private array $catalog;
    /** @var array<string,int> */
    private array $accounts = [];
    /** @var list<int> */
    private array $kinds = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Synthetic seed required');
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        $this->period = $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id,effective_from,accounting_framework) VALUES (?,'2026-01-01','cz_504')")->execute([$this->supplier]);
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        foreach (['311' => 'asset', '602' => 'revenue', '604' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts (supplier_id,account_code,name,account_type) VALUES (?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Synthetic ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Odběratel", "Test 1", "Praha", "11000", ?, "customer@example.invalid", "cs", ?, 1, 0)'
        )->execute([$this->supplier, $country, $currency]);
        $this->client = (int) $this->pdo->lastInsertId();
        $this->dimensions = $container->get(DimensionService::class);
        $this->dimensions->setEnabled($this->supplier, true);
        $this->assignments = $container->get(DimensionAssignmentRepository::class);
        $this->posting = $container->get(PostingService::class);
        $this->service = $container->get(NonprofitTaxAssessmentService::class);
        $this->guard = $container->get(NonprofitTaxAssessmentGuard::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** @return array<string,array{0:bool}> */
    public static function states(): array
    {
        return ['živý doklad' => [false], 'stornovaný doklad' => [true]];
    }

    /** @return array<string,array{0:bool,1:?string}> */
    public static function confirmedStates(): array
    {
        return ['živý doklad' => [false, null], 'stornovaný doklad' => [true, null], 'stornovaný v dalším období' => [true, '2027-01-10']];
    }

    /**
     * Posouzení potvrzené původní cestou (řádky v JSON) zastará i u dokladu stornovaného v témže období: do otisku jeho snímku
     * vstupuje celá hlavní kniha a dimenze všech řádků období, i těch, které podklady jako zrušené vynechávají.
     */
    #[DataProvider('confirmedStates')]
    public function testChangeInConfirmedPeriodMakesAssessmentStaleLikeLiveDocument(bool $cancelled, ?string $reversalDate): void
    {
        $rent = $this->kind('RENT');
        $other = $this->kind('OTHER');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);
        $reversal = null;
        if ($cancelled) {
            if ($reversalDate !== null) (new AccountingPeriodRepository($this->db))->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
            $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]
                + ($reversalDate === null ? [] : ['entry_date' => $reversalDate]));
            $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        }
        $this->confirm();
        self::assertTrue($this->guard->closingCheck($this->supplier, $this->period)['complete'], 'Posouzení je potvrzené k aktuálním podkladům.');

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($other), null);

        $kindType = (int) $this->catalog['activity_kind']['id'];
        self::assertSame($other, $this->revenueLine($entry)[$kindType] ?? null);
        if ($reversal !== null) {
            self::assertSame($this->revenueLine($entry), $this->revenueLine($reversal), 'Pár nese stejnou buňku J6.');
        }
        $check = $this->guard->closingCheck($this->supplier, $this->period);
        self::assertFalse($check['complete'], 'Posouzení po změně dimenzí zastaralo stejně jako u živého dokladu.');
        self::assertContains('assessment_stale', array_column($check['findings'], 'code'));
    }

    /** @return array<string,array{0:bool}> */
    public static function saveOrBulk(): array
    {
        return ['uložení dokladu' => [false], 'hromadná akce' => [true]];
    }

    #[DataProvider('saveOrBulk')]
    public function testReversalInFramework504RefusesRemovedActivity(bool $bulk): void
    {
        // Originál leží v roce mimo vyhlášku 504, protizápis v roce 504: systémová dimenze se na protizápisu
        // kontroluje stejně jako na živém zápisu z toho roku a odebraný druh činnosti uložení odmítne celé.
        $rent = $this->kind('RENT');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);
        (new AccountingPeriodRepository($this->db))->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor, 'entry_date' => '2027-01-10']);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ? AND effective_from = '2026-01-01'")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id,effective_from,accounting_framework) VALUES (?,'2027-01-01','cz_504')")->execute([$this->supplier]);
        $before = [$this->revenueLine($entry), $this->revenueLine($reversal)];

        if ($bulk) {
            // Hromadná akce doklad přeskočí s kódem a hláškou se zápisem, nespadne celá.
            $ctx = new \MyInvoice\Service\Accounting\Bulk\BulkContext(0, $this->supplier, $this->actor, 'invoices', [
                'dimensions' => [['type_id' => (int) $this->catalog['activity']['id'], 'mode' => 'clear', 'value_id' => null]], 'scope' => 'document',
            ], null);
            $item = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Bulk\SetDimensionsOperation::class)
                ->evaluate($ctx, ['source_type' => 'invoice', 'source_id' => $invoice, 'entry_date' => '2026-06-10']);
            self::assertSame('skipped', $item['status'], json_encode($item));
            self::assertSame('dimension_required', $item['reason_code']);
            self::assertStringEndsWith('Zápis: #' . $reversal, (string) $item['message']);
            self::assertSame($before, [$this->revenueLine($entry), $this->revenueLine($reversal)]);
            return;
        }
        try {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [], null);
            self::fail('Protizápis v roce 504 bez druhu činnosti se musí odmítnout.');
        } catch (\MyInvoice\Service\Accounting\Dimension\DimensionException $e) {
            // DimensionException jako u dokladu: hromadná akce doklad přeskočí s důvodem, nespadne celá.
            self::assertSame('dimension_required', $e->errorCode);
            self::assertStringEndsWith('Zápis: #' . $reversal, $e->getMessage(), 'Hláška jmenuje protizápis, který brání.');
        }

        self::assertSame($before, [$this->revenueLine($entry), $this->revenueLine($reversal)], 'Zápis ani protizápis se nezměnil.');
        self::assertSame($rent, $this->assignments->documentDimensions($this->supplier, 'invoice', $invoice)['header'][(int) $this->catalog['activity_kind']['id']] ?? null);
    }

    public function testPairCorrectionInFramework504RefusesRemovedActivity(): void
    {
        // Zápis leží v roce mimo vyhlášku 504, opravný zápis přeúčtované dvojice v roce 504: odebraný druh
        // činnosti by na něm chyběl, uložení se odmítne celé a hláška jmenuje opravný zápis.
        $rent = $this->kind('RENT-C');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplier, $entry]);
        (new AccountingPeriodRepository($this->db))->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$this->period]);
        $repost = Bootstrap::buildContainer()->get(\MyInvoice\Service\Accounting\Pair\JournalPairCorrectionService::class)
            ->repostPair($this->supplier, $entry, 1, ['debit_account_code' => '311', 'credit_account_code' => '604'], ['entry_date' => '2027-01-10', 'user_id' => $this->actor]);
        self::assertSame('correction_entry', $repost['mode']);
        $this->pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE id = ?")->execute([$this->period]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ? AND effective_from = '2026-01-01'")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id,effective_from,accounting_framework) VALUES (?,'2027-01-01','cz_504')")->execute([$this->supplier]);
        $before = [$this->assignments->entryLineDimensions($this->supplier, $entry), $this->assignments->entryLineDimensions($this->supplier, $repost['entry_id'])];

        try {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [], null);
            self::fail('Opravný zápis v roce 504 bez druhu činnosti se musí odmítnout.');
        } catch (\MyInvoice\Service\Accounting\Dimension\DimensionException $e) {
            self::assertSame('dimension_required', $e->errorCode);
            self::assertStringEndsWith('Zápis: #' . $repost['entry_id'], $e->getMessage());
            self::assertNotSame([], $e->context['violations'] ?? []);
            self::assertInstanceOf(\MyInvoice\Service\Accounting\PostingException::class, $e->getPrevious());
        }

        self::assertSame($before, [$this->assignments->entryLineDimensions($this->supplier, $entry), $this->assignments->entryLineDimensions($this->supplier, $repost['entry_id'])]);
    }

    public function testLiveEntryRefusingRemovedActivityNamesEntry(): void
    {
        // Totéž pravidlo na živém zápisu: odebraný druh činnosti v roce 504 se odmítne a hláška jmenuje zápis.
        $rent = $this->kind('RENT-LIVE');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);

        try {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [], null);
            self::fail('Živý zápis v roce 504 bez druhu činnosti se musí odmítnout.');
        } catch (\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame('dimension_required', $e->errorCode);
            self::assertStringEndsWith('Zápis: #' . $entry, $e->getMessage());
        }
    }

    /** Činnost odvozená ze střediska, které doklad už nemá, na stornovaném páru nezůstane: pravidlo rozhodne jako u živého. */
    #[DataProvider('states')]
    public function testActivityDerivedFromReplacedCenterDoesNotStay(bool $cancelled): void
    {
        $centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $value = fn (string $code): int => (int) $this->dimensions->createValue($this->supplier, $centerType, ['code' => $code, 'name' => 'Středisko ' . $code])['id'];
        [$a, $b] = [$value('A'), $value('B')];
        $activityType = (int) $this->catalog['activity']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        (new \MyInvoice\Service\Accounting\Dimension\DimensionImplicationService($this->db))->set($this->supplier, $a, $main, $this->actor);
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$centerType => $a], null);
        self::assertSame($main, $this->revenueLine($entry)[$activityType] ?? null);
        if ($cancelled) {
            $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
            $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        }

        try {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$centerType => $b], null);
            self::fail('Řádku v roce 504 bez Činnosti brání pravidlo, zastaralá odvozená hodnota ho nesmí obejít.');
        } catch (\MyInvoice\Service\Accounting\Dimension\DimensionException|\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame('dimension_required', $e->errorCode);
        }
        self::assertSame($a, $this->revenueLine($entry)[$centerType] ?? null);
    }

    /** Mimo vyhlášku 504 výměna střediska projde: Činnost odvozená ze starého zmizí z páru, z ručního střediska zůstane. */
    #[DataProvider('saveOrBulk')]
    public function testDerivedActivityFollowsItsCenterOnCancelledPair(bool $manual): void
    {
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        $centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $value = fn (string $code): int => (int) $this->dimensions->createValue($this->supplier, $centerType, ['code' => $code, 'name' => 'Středisko ' . $code])['id'];
        [$a, $b] = [$value('A'), $value('B')];
        $activityType = (int) $this->catalog['activity']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        (new \MyInvoice\Service\Accounting\Dimension\DimensionImplicationService($this->db))->set($this->supplier, $a, $main, $this->actor);
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        if ($manual) {
            $line = (int) $this->pdo->query('SELECT id FROM journal_entry_lines WHERE entry_id = ' . $entry . ' AND account_id = ' . $this->accounts['602'])->fetchColumn();
            $this->dimensions->saveEntryLines($this->supplier, $entry, [$line => [$centerType => $a]]);
        } else {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$centerType => $a], null);
        }
        self::assertSame($main, $this->revenueLine($entry)[$activityType] ?? null);
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $manual ? [] : [$centerType => $b], null);

        foreach ([$entry, $reversal] as $id) self::assertEquals($manual ? [$centerType => $a, $activityType => $main] : [$centerType => $b], $this->revenueLine($id));
    }

    /** Činnost zadanou na páru v deníku výměna střediska nepřepíše, i když by ji středisko odvodilo jinak. */
    public function testManualActivityOnCancelledPairSurvivesCenterChange(): void
    {
        $centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $value = fn (string $code): int => (int) $this->dimensions->createValue($this->supplier, $centerType, ['code' => $code, 'name' => 'Středisko ' . $code])['id'];
        [$a, $b] = [$value('A'), $value('B')];
        $activityType = (int) $this->catalog['activity']['id'];
        [$main, $economic] = [(int) $this->catalog['activity']['values']['main'], (int) $this->catalog['activity']['values']['economic']];
        foreach ([$a, $b] as $center) (new \MyInvoice\Service\Accounting\Dimension\DimensionImplicationService($this->db))->set($this->supplier, $center, $main, $this->actor);
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$centerType => $a], null);
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        foreach ([$entry, $reversal] as $id) {
            $line = (int) $this->pdo->query('SELECT id FROM journal_entry_lines WHERE entry_id = ' . $id . ' AND account_id = ' . $this->accounts['602'])->fetchColumn();
            $this->dimensions->saveEntryLines($this->supplier, $id, [$line => [$centerType => $a, $activityType => $economic]]);
        }

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$centerType => $b], null);

        foreach ([$entry, $reversal] as $id) self::assertEquals([$centerType => $b, $activityType => $economic], $this->revenueLine($id));
    }

    /** Vrácení staré akce, která pár neměnila: ruční středisko na páru zůstane i s Činností, kterou odvodilo. */
    public function testRollbackOfOldActionKeepsActivityOfManualCenter(): void
    {
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        $centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $value = fn (string $code): int => (int) $this->dimensions->createValue($this->supplier, $centerType, ['code' => $code, 'name' => 'Středisko ' . $code])['id'];
        [$own, $manual, $new] = [$value('A'), $value('B'), $value('C')];
        $activityType = (int) $this->catalog['activity']['id'];
        [$main, $economic] = [(int) $this->catalog['activity']['values']['main'], (int) $this->catalog['activity']['values']['economic']];
        foreach ([$own => $economic, $manual => $main] as $center => $activity) (new \MyInvoice\Service\Accounting\Dimension\DimensionImplicationService($this->db))->set($this->supplier, $center, $activity, $this->actor);
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $line = (int) $this->pdo->query('SELECT id FROM journal_entry_lines WHERE entry_id = ' . $entry . ' AND account_id = ' . $this->accounts['602'])->fetchColumn();
        $this->dimensions->saveEntryLines($this->supplier, $entry, [$line => [$centerType => $manual]]);
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        $row = static fn (int $id): array => ['kind' => 'header', 'no' => 0, 'line_id' => null, 'dimensions' => [$centerType => $id], 'splits' => []];
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$centerType => $new], []);

        $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, [$row($own)], \MyInvoice\Service\Accounting\Dimension\DimensionService::snapshotFingerprint([$row($new)]));

        foreach ([$entry, $reversal] as $id) self::assertEquals([$centerType => $manual, $activityType => $main], $this->revenueLine($id));
    }

    /** Živý zápis bez povinné Činnosti, kterou nemá ani doklad: vrácení ji neodebere a odmítne se s číslem zápisu. */
    public function testBulkRestoreOfLiveEntryWithoutRequiredActivityIsRefused(): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $applied = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $activity, 'mode' => 'set', 'value_id' => $main]], 'document', false);
        self::assertSame([$activity => $main], $this->revenueLine($entry));

        try {
            $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $applied['before'], $applied['fingerprint_after'], $applied['after']);
            self::fail('Povinnou Činnost vrácení odebrat nesmí.');
        } catch (\MyInvoice\Service\Accounting\Dimension\DimensionException $e) {
            self::assertSame('dimension_required', $e->errorCode);
            self::assertStringEndsWith('Zápis: #' . $entry, $e->getMessage());
        }
        self::assertSame([$activity => $main], $this->revenueLine($entry));
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function requiredActivitySources(): array
    {
        return ['z hlavičky, uložení' => [true, false], 'z hlavičky, hromadně a zpět' => [true, true],
            'z pravidla, uložení' => [false, false], 'z pravidla, hromadně a zpět' => [false, true]];
    }

    /**
     * Povinnou Činnost, kterou položky určují různě, řádek stornovaného páru nenese. Změna střediska na ní neskončí a nedoplní
     * ji hlavička, pravidlo ani středisko, ze kterého se odvozuje. Vrácení akce vrátí řádky prázdné.
     */
    #[DataProvider('requiredActivitySources')]
    public function testMissingRequiredActivityDoesNotBlockOtherChangeOfPair(bool $fromHeader, bool $bulk): void
    {
        $centerType = $this->dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $center = (int) $this->dimensions->createValue($this->supplier, $centerType, ['code' => 'RQ', 'name' => 'Středisko RQ'])['id'];
        $activity = (int) $this->catalog['activity']['id'];
        [$main, $economic] = [(int) $this->catalog['activity']['values']['main'], (int) $this->catalog['activity']['values']['economic']];
        if (!$fromHeader) {
            (new \MyInvoice\Service\Accounting\Dimension\DimensionRuleService($this->db))->create($this->supplier,
                ['dimension_type_id' => $activity, 'account_mask' => '6', 'enforcement' => 'warning', 'default_value_id' => $main]);
        }
        $invoice = $this->invoice();
        $this->pdo->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
            SELECT invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, 1 FROM invoice_items WHERE invoice_id = ?')->execute([$invoice]);
        $entry = $this->post($invoice);
        $header = $fromHeader ? [$activity => $main] : [];
        $items = $fromHeader ? [2 => [$activity => $economic]] : [1 => [$activity => $main], 2 => [$activity => $economic]];
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, $header, $items);
        // Storno zápisu z doby před povinnou Činností.
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_504' WHERE supplier_id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        foreach ([$entry, $reversal] as $id) self::assertSame([], $this->revenueLine($id));

        if ($bulk) {
            $applied = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $centerType, 'mode' => 'set', 'value_id' => $center]], 'document', false);
        } else {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $header + [$centerType => $center], $items);
        }
        foreach ([$entry, $reversal] as $id) self::assertSame([$centerType => $center], $this->revenueLine($id));

        if ($bulk) {
            $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $applied['before'], $applied['fingerprint_after'], $applied['after']);
            foreach ([$entry, $reversal] as $id) self::assertSame([], $this->revenueLine($id));
        }
    }

    /**
     * Prázdná povinná Činnost stornovaného páru: hromadná akce ji nastaví a vrácení ji zase nechá prázdnou. Vlastní Činnost řádků,
     * kterou doklad nezná, vrácení obnoví.
     */
    #[DataProvider('ownActivities')]
    public function testBulkRestoreReturnsActivityOfPair(bool $own): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        [$main, $economic] = [(int) $this->catalog['activity']['values']['main'], (int) $this->catalog['activity']['values']['economic']];
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_500' WHERE supplier_id = ?")->execute([$this->supplier]);
        $reversal = $this->posting->reverse($this->supplier, $entry, ['user_id' => $this->actor, 'posted_by' => $this->actor]);
        $this->pdo->prepare("UPDATE supplier_accounting_frameworks SET accounting_framework = 'cz_504' WHERE supplier_id = ?")->execute([$this->supplier]);
        $this->pdo->prepare("UPDATE invoices SET status = 'cancelled' WHERE id = ?")->execute([$invoice]);
        $had = $own ? [$activity => $economic] : [];
        foreach ($own ? [$entry, $reversal] : [] as $id) {
            $stmt = $this->pdo->prepare('SELECT id FROM journal_entry_lines WHERE entry_id = ? AND account_id = ?');
            $stmt->execute([$id, $this->accounts['602']]);
            $this->assignments->replaceLineDimensions($this->supplier, (int) $stmt->fetchColumn(), $had);
        }

        $applied = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $activity, 'mode' => 'set', 'value_id' => $main]], 'document', false);
        foreach ([$entry, $reversal] as $id) self::assertSame([$activity => $main], $this->revenueLine($id));
        $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $applied['before'], $applied['fingerprint_after'], $applied['after']);

        foreach ([$entry, $reversal] as $id) self::assertSame($had, $this->revenueLine($id));
    }

    /** @return array<string,array{0:bool}> */
    public static function ownActivities(): array
    {
        return ['prázdná' => [false], 'vlastní' => [true]];
    }

    /** @return array<int,int> */
    private function cell(int $kind): array
    {
        return [
            (int) $this->catalog['activity']['id'] => (int) $this->catalog['activity']['values']['main'],
            (int) $this->catalog['activity_kind']['id'] => $kind,
            (int) $this->catalog['tax_regime']['id'] => (int) $this->catalog['tax_regime']['values']['exempt'],
        ];
    }

    private function kind(string $code): int
    {
        $this->pdo->prepare('INSERT INTO dimension_values (type_id,supplier_id,code,name) VALUES (?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, $code, 'Syntetický druh ' . $code]);
        return $this->kinds[] = (int) $this->pdo->lastInsertId();
    }

    private function invoice(): int
    {
        $currency = (int) $this->pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $vat = (int) $this->pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare(
            'INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date, currency_id, reverse_charge,
                total_without_vat, total_vat, total_with_vat, paid_total, status, vat_classification_code, created_by)
             VALUES (?, "J6STORNO", "invoice", ?, "2026-06-01", "2026-06-01", "2026-06-01", ?, 0, 120, 0, 120, 0, "sent", "1", ?)'
        )->execute([$this->supplier, $this->client, $currency, $this->actor]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Nájem", 1, "ks", 120, ?, 0, 120, 0, 120, 0)'
        )->execute([$id, $vat]);
        return $id;
    }

    private function post(int $invoice): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries (supplier_id,period_id,entry_date,source_type,source_id) VALUES (?,?,'2026-06-01','invoice',?)")
            ->execute([$this->supplier, $this->period, $invoice]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ([['311', 'debit'], ['602', 'credit']] as $no => [$account, $side]) {
            $this->pdo->prepare("INSERT INTO journal_entry_lines (supplier_id,entry_id,line_no,account_id,side,amount) VALUES (?,?,?,?,?,'120.00')")
                ->execute([$this->supplier, $entry, $no, $this->accounts[$account], $side]);
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at = NOW() WHERE id = ?')->execute([$entry]);
        return $entry;
    }

    private function confirm(): void
    {
        $snapshot = $this->service->read($this->supplier, $this->period)['snapshot'];
        $assessment = ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy a posouzení §17a'], 'activities' => [], 'decisions' => [], 'funding' => []];
        foreach ($snapshot['sources'] as $source) {
            $assessment['decisions'][$source['id']] = ['title' => 'rent', 'evidence' => 'Syntetický podklad ' . $source['id'],
                'legal_basis' => 'zdp_24_1', 'deductible_cents' => $source['amount_cents']];
        }
        foreach ($this->kinds as $kind) {
            $assessment['activities'][$kind] = ['evidence' => 'Doložená činnost'];
        }
        $this->service->confirm($this->supplier, $this->period, $assessment, $snapshot['input_hash'], 'Kontrola podkladů', 'confirm', $this->actor);
    }

    /** @return array<int,int> typ => hodnota výnosového řádku */
    private function revenueLine(int $entryId): array
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id = ? AND l.entry_id = ? AND l.account_id = ?');
        $stmt->execute([$this->supplier, $entryId, $this->accounts['602']]);
        $line = (int) $stmt->fetchColumn();
        $dims = $this->assignments->lineDimensions($this->supplier, [$line])[$line] ?? [];
        ksort($dims);
        return $dims;
    }
}
