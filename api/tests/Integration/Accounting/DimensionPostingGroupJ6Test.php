<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Repository\DimensionDefaultRepository;
use MyInvoice\Repository\DimensionRuleRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionAccountMapService;
use MyInvoice\Service\Accounting\Dimension\DimensionImplicationService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\DocumentRepostService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Dimenze dokladu převzatého skupinou zápisů ({@see DocumentPostingGroup}) v období s potvrzeným
 * posouzením J6: změna se promítne do vlastněného zápisu a posouzení zastará jako u přímého.
 */
#[Group('integration')]
final class DimensionPostingGroupJ6Test extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private DimensionService $dimensions;
    private DimensionAssignmentRepository $assignments;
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
        foreach (['311' => 'asset', '602' => 'revenue'] as $code => $type) {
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
        $this->service = $container->get(NonprofitTaxAssessmentService::class);
        $this->guard = $container->get(NonprofitTaxAssessmentGuard::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** Činnost odvozená ze střediska dokladu se po jeho změně odvodí znovu; zrušená implikace ji nesmaže. */
    public function testDerivedActivityFollowsDocumentAndSurvivesRevokedImplication(): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = $this->catalog['activity']['values'];
        $types = $this->dimensions->ensureDefaultTypes($this->supplier, ['projekt', 'stredisko']);
        $implications = new DimensionImplicationService($this->db);
        $centers = [];
        foreach (['C1' => $main, 'C2' => $economic, 'C3' => $main] as $code => $target) {
            $centers[] = $id = (int) $this->dimensions->createValue($this->supplier, $types['cost_center'], ['code' => $code, 'name' => $code])['id'];
            $implications->set($this->supplier, $id, (int) $target, $this->actor);
        }
        $cell = array_diff_key($this->cell($this->kind('RENT')), [$activity => 0]);
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        (new DocumentPostingGroup($this->db))->attach($this->supplier, 'invoice', $invoice, [$entry]);
        $save = fn (array $dims, array $splits = []): array => $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $cell + $dims, null, false, $splits);
        $activityOf = function () use ($entry, $activity): array {
            $line = $this->revenueLineId($entry);
            return [$this->assignments->lineDimensions($this->supplier, [$line])[$line][$activity] ?? null,
                array_keys($this->assignments->lineSplits($this->supplier, [$line])[$line][$activity] ?? [])];
        };

        $save([], [0 => [$types['cost_center'] => [['value_id' => $centers[0], 'share' => 0.5], ['value_id' => $centers[1], 'share' => 0.5]]]]);
        self::assertEqualsCanonicalizing([$main, $economic], $activityOf()[1], 'Rozpad střediska odvodí rozpad Činnosti.');
        $save([$types['cost_center'] => $centers[2]], []);
        self::assertSame([$main, []], $activityOf(), 'Odvozený rozpad nahradí jediná Činnost nového střediska.');
        $save([$types['cost_center'] => $centers[1]], []);
        self::assertSame([$economic, []], $activityOf());

        $project = (int) $this->dimensions->createValue($this->supplier, $types['project'], ['code' => 'PR', 'name' => 'PR'])['id'];
        // Přemapované středisko: uložení jiného typu zaúčtovaný řádek do jiné činnosti nepřeřadí.
        $implications->set($this->supplier, $centers[1], (int) $main, $this->actor);
        $save([$types['cost_center'] => $centers[1], $types['project'] => $project], []);
        self::assertSame([$economic, []], $activityOf());
        $save([$types['cost_center'] => $centers[1]], []);
        $implications->set($this->supplier, $centers[1], null, $this->actor);
        $save([$types['cost_center'] => $centers[1], $types['project'] => $project], []);
        self::assertSame([$economic, []], $activityOf(), 'Zrušená implikace zařazení zaúčtovaného řádku nesmaže.');
    }

    /** Přenesené středisko si nese svou Činnost; výchozí středisko klienta ji nepřepíše. */
    #[DataProvider('repostActivityOrigins')]
    public function testRepostKeepsActivityOfCarriedCenter(?string $ref): void
    {
        [$types, $default, $imported, $implications] = $this->centers();
        ['main' => $main, 'economic' => $economic] = $this->catalog['activity']['values'];
        $activity = (int) $this->catalog['activity']['id'];
        $implications->set($this->supplier, $default, (int) $main, $this->actor);
        $implications->set($this->supplier, $imported, (int) $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        (new DimensionDefaultRepository($this->db))->replace($this->supplier, 'client', $this->client, [$types['cost_center'] => $default]);
        $this->stamp($entries[0], [$types['cost_center'] => $imported, $activity => (int) $economic],
            $ref !== null ? [$activity => ['origin' => 'derived', 'ref' => $ref . $imported]] : []);
        // Zrušené mapování zařazení zaúčtovaného řádku nemění ani při přeúčtování.
        if ($ref !== null) $implications->set($this->supplier, $imported, null, $this->actor);

        $entry = $this->repost($invoice, 1);

        self::assertEquals([$types['cost_center'] => $imported, $activity => (int) $economic], $this->revenueLine($entry));
    }

    /** @return array<string,array{0:?string}> */
    public static function repostActivityOrigins(): array
    {
        return ['převzatá Činnost' => [null], 'odvozená při zaúčtování' => ['implication:'], 'odvozená hromadným zařazením' => ['j6_bulk:7:implication:']];
    }

    /** Činnost odvozená ze střediska, které už doklad nemá, se přeúčtováním nepřenese; odvodí se z nového. */
    public function testRepostDropsActivityDerivedFromReplacedCenter(): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $main = (int) $this->catalog['activity']['values']['main'];
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        $implications->set($this->supplier, $old, $main, $this->actor);
        $implications->set($this->supplier, $new, $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], []);

        self::assertEquals([$types['cost_center'] => $new, $activity => $economic], $this->revenueLine($this->repost($invoice, 1)));
    }

    /** Nové středisko bez mapování Činnost nemá: přeúčtování si o ni řekne, místo aby tiše nechalo starou. */
    public function testRepostAsksForActivityWhenReplacedCenterHasNone(): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $main = (int) $this->catalog['activity']['values']['main'];
        $activity = (int) $this->catalog['activity']['id'];
        $implications->set($this->supplier, $old, $main, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], []);

        $this->expectException(PostingException::class);
        $this->expectExceptionMessage('nemá dimenzi „Činnost"');
        $this->repost($invoice, 1);
    }

    /** Činnost odvozená jen z textového střediska řádku přejde, i když ji implikace dnes neurčí. */
    public function testRepostKeepsActivityDerivedFromTextCenter(): void
    {
        [, $center] = $this->centers();
        $main = (int) $this->catalog['activity']['values']['main'];
        $activity = (int) $this->catalog['activity']['id'];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'j6_bulk:7:implication:' . $center]]);

        self::assertSame([$activity => $main], $this->revenueLine($this->repost($invoice, 1)));
    }

    /** Sloučené řádky s různými středisky, ale stejnou odvozenou Činností ji nesmí ztratit. */
    public function testRepostKeepsCommonActivityOfMergedCenters(): void
    {
        [$types, $a, $b] = $this->centers();
        $main = (int) $this->catalog['activity']['values']['main'];
        $activity = (int) $this->catalog['activity']['id'];
        [$invoice, $entries] = $this->taken(2);
        foreach ([$a, $b] as $i => $center) {
            $this->stamp($entries[$i], [$types['cost_center'] => $center, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $center]]);
        }

        self::assertSame([$activity => $main], $this->revenueLine($this->repost($invoice, 1, 240.0)));
    }

    /** Dostane-li řádek z nového střediska jinou Činnost, druh a daňový režim té původní se nepřenesou. */
    #[DataProvider('documentChangePaths')]
    public function testRepostDropsKindAndRegimeOfReplacedActivity(bool $save): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        $implications->set($this->supplier, $new, $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old] + $this->cell($this->kind('REP')), [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);
        if ($save) {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);
            self::assertEquals([$types['cost_center'] => $new, $activity => $economic], $this->revenueLine($entries[0]));
        } else {
            $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], []);
        }

        self::assertEquals([$types['cost_center'] => $new, $activity => $economic], $this->revenueLine($this->repost($invoice, 1)));
    }

    /** @return array<string,array{0:bool}> */
    public static function documentChangePaths(): array
    {
        return ['změna až při přeúčtování' => [false], 'uložení dokladu před přeúčtováním' => [true]];
    }

    /** Činnost z pravidla ustoupí implikaci nového střediska stejně při uložení jako při přeúčtování. */
    #[DataProvider('documentChangePaths')]
    public function testImplicationOfNewCenterReplacesRuleActivity(bool $save): void
    {
        [$types, , $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        $implications->set($this->supplier, $new, $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], $this->cell($this->kind('RUL')), [$activity => ['origin' => 'rule_default', 'ref' => 'rule:1']]);
        $expected = [$types['cost_center'] => $new, $activity => $economic];
        if ($save) {
            $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);
            self::assertEquals($expected, $this->revenueLine($entries[0]));
        } else {
            $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], []);
        }

        self::assertEquals($expected, $this->revenueLine($this->repost($invoice, 1)));
    }

    /** Doplnění druhu po změně Činnosti nesmí na řádek vrátit účtotvornou hodnotu, kterou kontrola účtu odmítla. */
    public function testDroppedKindDoesNotBringBackRejectedDrivingDefault(): void
    {
        [$types, $center] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], $this->cell($this->kind('DRV')));
        $this->pdo->prepare("INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
            SELECT supplier_id, '602.100', 'Analytika', account_type, normal_side, 0, id, 1, tax_deductibility FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '602'
            ON DUPLICATE KEY UPDATE is_active = 1")->execute([$this->supplier]);
        $this->dimensions->updateType($this->supplier, $types['cost_center'], ['drives_accounts' => true]);
        (new DimensionAccountMapService($this->db))->saveForValue($this->supplier, $center, [['synthetic_code' => '602', 'analytic_code' => '602.100']], $this->actor);
        (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => $types['cost_center'], 'account_mask' => '602', 'enforcement' => 'none', 'default_value_id' => $center,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$activity => $economic], null);

        self::assertSame([$activity => $economic], $this->revenueLine($entries[0]));
    }

    /** Výměna střediska sundá odvozenou Činnost, i když firma mezitím zrušila poslední implikaci. */
    public function testSaveDropsStaleActivityWithoutImplications(): void
    {
        [$types, $old, $new] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => $activity, 'account_mask' => '602', 'enforcement' => 'none', 'default_value_id' => $economic,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => (int) $this->catalog['activity']['values']['main']],
            [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);

        self::assertEquals([$types['cost_center'] => $new, $activity => $economic], $this->revenueLine($entries[0]));
    }

    /** Uzavřená hodnota zadaná i na dokladu přeúčtování skupiny neblokuje. */
    public function testRepostKeepsClosedValueAlsoSetOnDocument(): void
    {
        $cell = $this->cell($this->kind('DOC'));
        [$invoice, $entries] = $this->taken(2);
        foreach ($entries as $entry) $this->stamp($entry, $cell);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, $cell, []);
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$cell[(int) $this->catalog['activity_kind']['id']]]);

        // Podruhé už hodnotu na řádek dal doklad a nic převzatého se nepřenáší.
        foreach ([1, 2] as $_) self::assertEquals($cell, $this->revenueLine($this->repost($invoice, 2)));
    }

    /** Hodnotu, kterou uživatel mezitím uzavřel, smí přeúčtovaný zápis nést dál. */
    public function testRepostCarriesClosedSystemValue(): void
    {
        $cell = $this->cell($this->kind('OLD'));
        [$invoice, $entries] = $this->taken(2);
        foreach ($entries as $entry) $this->stamp($entry, $cell);
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$cell[(int) $this->catalog['activity_kind']['id']]]);

        self::assertEquals($cell, $this->revenueLine($this->repost($invoice, 2)));
    }

    /** Doklad s jinou Činností nedostane z původního řádku druh ani daňový režim, které k ní nepatří. */
    public function testRepostDoesNotMixSystemTypesWithDocumentActivity(): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $economic = (int) $this->catalog['activity']['values']['economic'];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], $this->cell($this->kind('MIX')));
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $economic], []);

        self::assertSame([$activity => $economic], $this->revenueLine($this->repost($invoice, 1)));
    }

    /** @return array{0:array<string,int>, 1:int, 2:int, 3:DimensionImplicationService} */
    private function centers(): array
    {
        $types = $this->dimensions->ensureDefaultTypes($this->supplier, ['projekt', 'stredisko']);
        $value = fn (string $code): int => (int) $this->dimensions->createValue($this->supplier, $types['cost_center'], ['code' => $code, 'name' => $code])['id'];
        return [$types, $value('R1'), $value('R2'), new DimensionImplicationService($this->db)];
    }

    /** @return array{0:int, 1:list<int>} faktura s převzatými zápisy; jediný nese zdroj dokladu */
    private function taken(int $count): array
    {
        $invoice = $this->invoice();
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $entries[] = $entry = $this->post($invoice);
            // Zdroj smí nést jen jeden aktivní zápis; ve skupině ho tu nenese žádný.
            if ($count > 1) $this->pdo->prepare("UPDATE journal_entries SET source_type = 'manual', source_id = NULL WHERE id = ?")->execute([$entry]);
        }
        (new DocumentPostingGroup($this->db))->attach($this->supplier, 'invoice', $invoice, $entries);
        return [$invoice, $entries];
    }

    /** @param array<int,int> $dims */
    private function stamp(int $entry, array $dims, array $origins = []): void
    {
        $this->assignments->replaceLineDimensions($this->supplier, $this->revenueLineId($entry), $dims, $origins);
    }

    private function repost(int $invoice, int $entries, float $amount = 120.0): int
    {
        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $lines = [];
        for ($i = 0; $i < $entries; $i++) {
            array_push($lines, ['account_code' => '311', 'side' => 'debit', 'amount' => $amount], ['account_code' => '602', 'side' => 'credit', 'amount' => $amount]);
        }
        return (int) $container->get(DocumentRepostService::class)->repost($this->supplier, 'invoice', $invoice, $lines, ['posted_by' => $this->actor, 'user_id' => $this->actor])['entry_id'];
    }

    /** Výnosový řádek nese jen zápis vlastněný skupinou: J6 čte jeho buňku, doklad ji mění i tam. */
    public function testChangeReachingOwnedEntryMakesAssessmentStale(): void
    {
        $rent = $this->kind('RENT');
        $other = $this->kind('OTHER');
        $invoice = $this->invoice();
        $entry = $this->post($invoice);
        $this->pdo->prepare("UPDATE journal_entries SET source_type = 'manual', source_id = NULL WHERE id = ?")->execute([$entry]);
        // Přímý zápis téhož dokladu vedle vlastněného.
        $direct = $this->post($invoice);
        (new DocumentPostingGroup($this->db))->attach($this->supplier, 'invoice', $invoice, [$entry, $direct]);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($rent), null);
        $this->confirm();
        self::assertTrue($this->guard->closingCheck($this->supplier, $this->period)['complete'], 'Posouzení je potvrzené k aktuálním podkladům.');

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $this->cell($other), null);

        self::assertSame($other, $this->revenueLine($entry)[(int) $this->catalog['activity_kind']['id']] ?? null);
        $check = $this->guard->closingCheck($this->supplier, $this->period);
        self::assertFalse($check['complete']);
        self::assertContains('assessment_stale', array_column($check['findings'], 'code'));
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
             VALUES (?, "J6SKUPINA", "invoice", ?, "2026-06-01", "2026-06-01", "2026-06-01", ?, 0, 120, 0, 120, 0, "sent", "1", ?)'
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
        $line = $this->revenueLineId($entryId);
        $dims = $this->assignments->lineDimensions($this->supplier, [$line])[$line] ?? [];
        ksort($dims);
        return $dims;
    }

    private function revenueLineId(int $entryId): int
    {
        $stmt = $this->pdo->prepare('SELECT l.id FROM journal_entry_lines l WHERE l.supplier_id = ? AND l.entry_id = ? AND l.account_id = ?');
        $stmt->execute([$this->supplier, $entryId, $this->accounts['602']]);
        return (int) $stmt->fetchColumn();
    }
}
