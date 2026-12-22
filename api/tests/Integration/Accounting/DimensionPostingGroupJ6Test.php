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
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionImplicationService;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\DocumentRepostService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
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
        foreach (['211' => 'asset', '311' => 'asset', '602' => 'revenue'] as $code => $type) {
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

    /** Povinná Činnost chyběla řádku už před uložením a položky ji určují různě: uložení jiné dimenze projde a nic nedomýšlí. */
    #[DataProvider('missingActivities')]
    public function testMissingActivityWithDifferingItemsDoesNotBlockOtherChange(bool $rule, bool $header): void
    {
        [$types, $center] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        if ($rule) $this->activityDefault($main);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], []);
        $this->splitItems($invoice);
        $head = $header ? [$activity => $main] : [];
        $items = [1 => $header ? [] : [$activity => $main], 2 => [$activity => $economic]];
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, $head, array_filter($items));

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $head, array_map(static fn (array $dims): array => $dims + [$types['cost_center'] => $center], $items));

        self::assertSame([$types['cost_center'] => $center], $this->revenueLine($entries[0]));
        self::assertFalse($result['restamp']['needs_repost']);

        // Chybějící Činnost tím nezmizí z podkladů J6: posouzení nejde potvrdit ani uzavřít.
        $check = $this->guard->closingCheck($this->supplier, $this->period);
        self::assertFalse($check['complete']);
        self::assertContains('missing_activity', array_column($check['findings'], 'code'));
        try {
            $this->confirm();
            self::fail('Neúplné podklady nesmí jít potvrdit.');
        } catch (NonprofitTaxAssessmentException) {
        }
        self::assertContains('missing_activity', array_column($this->guard->closingCheck($this->supplier, $this->period)['findings'], 'code'));
    }

    /** Výjimka pro chybějící Činnost platí jen pro převzatý řádek, kterému chyběla, a jen u typu, který položky určují různě. */
    #[DataProvider('stillRequired')]
    public function testActivityStaysRequiredElsewhere(string $case): void
    {
        [$types, $center] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        $native = $case === 'native';
        [$invoice, $entries] = $native ? [$invoice = $this->invoice(), [$this->post($invoice)]] : $this->taken(1);
        $this->stamp($entries[0], $case === 'removed' ? [$activity => $main] : []);
        if ($case === 'removed') $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main], []);
        if (in_array($case, ['native', 'journal', 'repost'], true)) {
            $this->splitItems($invoice);
            $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [], $case === 'repost' ? [1 => [$activity => $main]] : [1 => [$activity => $main], 2 => [$activity => $economic]]);
        }
        $change = fn (): mixed => match ($case) {
            'native' => $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $center], [1 => [], 2 => [$activity => $economic]]),
            'journal' => $this->dimensions->saveEntryLines($this->supplier, $entries[0], [$this->revenueLineId($entries[0]) => [$types['cost_center'] => $center]]),
            'repost' => $this->repost($invoice, 1),
            'removed' => $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [], null),
            default => $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $center], null),
        };

        try {
            $change();
            self::fail('Povinná Činnost chybí.');
        } catch (PostingException|DimensionException $e) {
            self::assertSame('dimension_required', $e->errorCode);
        }
    }

    /** @return array<string,array{0:string}> */
    public static function stillRequired(): array
    {
        return ['doklad ji neurčuje' => ['undetermined'], 'odebraná hodnota' => ['removed'], 'úprava v deníku' => ['journal'], 'přeúčtování' => ['repost'], 'doklad z MyÚčta' => ['native']];
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function missingActivities(): array
    {
        return ['výchozí hodnota pravidla' => [true, false], 'bez pravidla' => [false, false], 'Činnost v hlavičce' => [false, true]];
    }

    /** Vrácení hromadné akce dá převzatému řádku přesně to, co nesl před ní: prázdnou i převzatou Činnost, i když se položky liší jinde. */
    #[DataProvider('bulkActivities')]
    public function testBulkActionOverActivityCanBeReverted(bool $byRule, bool $hadActivity, bool $itemsDiffer): void
    {
        [$types, $center, $other] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        if ($byRule) $this->activityDefault($main);
        [$invoice, $entries] = $this->taken(1);
        $before = $hadActivity ? [$activity => $economic] : [];
        $this->stamp($entries[0], $before, $hadActivity ? [$activity => ['origin' => 'module', 'ref' => 'taken_over']] : []);
        if ($itemsDiffer) {
            $this->splitItems($invoice);
            $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [], [1 => [$types['cost_center'] => $center], 2 => [$types['cost_center'] => $other]]);
        }

        $change = $byRule ? ['type_id' => $types['cost_center'], 'mode' => 'set', 'value_id' => $center] : ['type_id' => $activity, 'mode' => 'set', 'value_id' => $main];
        $done = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [$change], 'document', false);
        self::assertSame($main, $this->revenueLine($entries[0])[$activity] ?? null);

        $restored = $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $done['before'], $done['fingerprint_after']);
        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame($before, $this->revenueLine($entries[0]));
        if ($hadActivity) self::assertSame('module', $this->assignments->entryLineOrigins($this->supplier, $entries[0])[$this->revenueLineId($entries[0])][$activity]['origin']);
    }

    /** @return array<string,array{0:bool,1:bool,2:bool}> */
    public static function bulkActivities(): array
    {
        return ['doplněná pravidlem' => [true, false, false], 'doplněná akcí' => [false, false, false], 'přepsaná akcí' => [false, true, false], 'položky s různým střediskem' => [false, false, true]];
    }

    /** Stejně jde vrátit hromadná akce nad řádky zápisu v deníku, i s původem hodnot. */
    public function testBulkActionOverJournalLinesCanBeReverted(): void
    {
        [$types, $center] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        [, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $center], [$types['cost_center'] => ['origin' => 'module', 'ref' => 'taken_over']]);

        $done = $this->dimensions->bulkPatchEntryLines($this->supplier, $entries[0], [['type_id' => $activity, 'mode' => 'set', 'value_id' => (int) $this->catalog['activity']['values']['main']]], ['602'], false);
        $restored = $this->dimensions->bulkRestoreEntryLines($this->supplier, $entries[0], $done['before'], $done['fingerprint_after']);

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame([$types['cost_center'] => $center], $this->revenueLine($entries[0]));
        self::assertSame('module', $this->assignments->entryLineOrigins($this->supplier, $entries[0])[$this->revenueLineId($entries[0])][$types['cost_center']]['origin']);
    }

    /** Zápis účtovaný v MyÚčtu výjimku nemá: povinnou Činnost mu vrácení v deníku neodebere. */
    public function testJournalRestoreKeepsActivityRequiredOnNativeEntry(): void
    {
        $entry = $this->post($this->invoice());
        $done = $this->dimensions->bulkPatchEntryLines($this->supplier, $entry, [['type_id' => (int) $this->catalog['activity']['id'], 'mode' => 'set', 'value_id' => (int) $this->catalog['activity']['values']['main']]], ['602'], false);

        $this->expectExceptionMessageMatches('/Činnost/u');
        $this->dimensions->bulkRestoreEntryLines($this->supplier, $entry, $done['before'], $done['fingerprint_after']);
    }

    /** Různé Činnosti jde položkám zadat, i když je společný řádek nemá: uložení vyzve k přeúčtování. */
    #[DataProvider('hadActivity')]
    public function testDifferentActivitiesCanBeSetOnItems(bool $had, bool $rule): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], $had ? [$activity => $main] : []);
        if ($rule) $this->activityDefault($main);
        $this->splitItems($invoice);
        if ($had) $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main], []);

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [], [1 => [$activity => $main], 2 => [$activity => $economic]]);

        self::assertTrue($result['restamp']['needs_repost']);
        self::assertSame($had ? [$activity => $main] : [], $this->revenueLine($entries[0]));
    }

    /** @return array<string,array{0:bool,1:bool}> */
    public static function hadActivity(): array
    {
        return ['řádek bez Činnosti' => [false, false], 'řádek bez Činnosti, pravidlo ji má' => [false, true], 'Činnost dřív v hlavičce' => [true, false]];
    }

    /** Výměna střediska v hlavičce chce přeúčtování, jen když položkám změní Činnost, která z něj plyne. */
    #[DataProvider('replacedCenters')]
    public function testChangedCenterAsksForRepostOnlyWhenItChangesActivity(bool $sameActivity, bool $fromClient = false): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        $implications->set($this->supplier, $old, $main, $this->actor);
        if ($sameActivity) $implications->set($this->supplier, $new, $main, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], []);
        $this->splitItems($invoice);
        if ($fromClient) $this->dimensions->saveEntityDefaults($this->supplier, 'client', $this->client, [$types['cost_center'] => $old]);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, $fromClient ? [] : [$types['cost_center'] => $old], [2 => [$activity => $economic]]);

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);

        self::assertSame(!$sameActivity, $result['restamp']['needs_repost']);
        self::assertSame($new, $this->revenueLine($entries[0])[$types['cost_center']] ?? null);
    }

    /** @return array<string,array{0:bool,1?:bool}> */
    public static function replacedCenters(): array
    {
        return ['stejná Činnost' => [true], 'středisko dřív jen u klienta' => [true, true], 'středisko bez Činnosti' => [false]];
    }

    /** Druh z hlavičky dokladu patří i k nové Činnosti, i když ho řádek nese z jiného zařazení. */
    #[DataProvider('documentKinds')]
    public function testChangedActivityKeepsKindFromDocument(bool $split, bool $sameKind, bool $closed = false, bool $bulk = false): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        [$kind, $other] = [$this->kind('K1'), $this->kind('K2')];
        [$invoice, $entries] = $this->taken(1);
        $module = ['origin' => 'module', 'ref' => 'taken_over'];
        $this->stamp($entries[0], [$activity => $main, $kindType => $sameKind ? $kind : $other], [$activity => $module, $kindType => $module]);
        if ($split) $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main, $kindType => $kind], []);
        if ($closed) $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$kind]);

        if ($bulk) $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $activity, 'mode' => 'set', 'value_id' => $economic]], 'document', false);
        else $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$activity => $economic, $kindType => $kind], null);

        self::assertEquals([$activity => $economic, $kindType => $kind], $this->revenueLine($entries[0]));
    }

    /** Uzavřený druh hlavičky nezablokuje jiný druh jedné položky; nově zadat ho na doklad ani na položku nejde. */
    #[DataProvider('closedKinds')]
    public function testClosedKindOfHeaderAllowsOtherKindOnItem(bool $inHeader, bool $onFirst = false): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        [$closed, $other] = [$this->kind('K1'), $this->kind('K2')];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$activity => $main]);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main] + ($inHeader ? [$kindType => $closed] : []), $onFirst ? [1 => [$kindType => $closed]] : []);
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$closed]);
        if (!$inHeader) $this->expectExceptionMessageMatches('/uzavřen/iu');

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$activity => $main] + ($inHeader ? [$kindType => $closed] : []), [2 => [$kindType => $inHeader ? $other : $closed]]);

        self::assertTrue($result['restamp']['needs_repost']);
        self::assertSame($closed, $this->revenueLine($entries[0])[$kindType] ?? null);
    }

    /** @return array<string,array{0:bool,1?:bool}> */
    public static function closedKinds(): array
    {
        return ['druh hlavičky' => [true], 'nově na položce' => [false], 'přesunutý z jiné položky' => [false, true]];
    }

    /** @return array<string,array{0:bool,1:bool,2?:bool,3?:bool}> */
    public static function documentKinds(): array
    {
        return ['jedna položka' => [false, true], 'dvě položky' => [true, true], 'řádek měl jiný druh' => [false, false], 'druh dokladu je mezitím uzavřený' => [false, false, true], 'uzavřený druh, hromadná akce' => [false, false, true, true]];
    }

    /** Společná platba: vrácení akce nad jedním dokladem nezablokuje řádek druhého, kterému nově povinný typ chyběl i předtím. */
    public function testRollbackIgnoresMissingKindOfOtherDocumentOnSharedPayment(): void
    {
        $kindType = (int) $this->catalog['activity_kind']['id'];
        $kind = $this->kind('K1');
        $activity = [(int) $this->catalog['activity']['id'] => (int) $this->catalog['activity']['values']['main']];
        $docs = [$this->taken(1)[0]];
        $this->pdo->prepare('UPDATE invoices SET varsymbol = "J6SPOLECNA" WHERE id = ?')->execute([$docs[0]]);
        $docs[] = $this->taken(1)[0];
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count, matched_count)
            VALUES (?, 'shared.gpc', ?, '1000000005', '0100', 'CZK', '2026-06-02', 1, 0)")->execute([$this->supplier, sha1(uniqid('', true))]);
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, description, match_status) VALUES (?, '2026-06-02', 240, 'CZK', 'Společná úhrada', 'manual')")
            ->execute([(int) $this->pdo->lastInsertId()]);
        $tx = (int) $this->pdo->lastInsertId();
        foreach ($docs as $doc) {
            $this->pdo->prepare("INSERT INTO payment_matches (supplier_id, bank_transaction_id, invoice_id, amount, match_type) VALUES (?, ?, ?, 120, 'manual')")->execute([$this->supplier, $tx, $doc]);
        }
        $payment = $this->post($docs[0], 'bank', $tx, [['211', 'debit'], ['211', 'debit'], ['311', 'credit'], ['311', 'credit']]);
        foreach ($docs as $doc) $this->dimensions->saveDocument($this->supplier, 'invoice', $doc, $activity, null);
        $before = $this->assignments->entryLineDimensions($this->supplier, $payment);
        $done = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $docs[0], [['type_id' => $kindType, 'mode' => 'set', 'value_id' => $kind]], 'document', false);
        self::assertNotSame($before, $this->assignments->entryLineDimensions($this->supplier, $payment));
        (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => $kindType, 'account_mask' => '311', 'enforcement' => 'error', 'default_value_id' => null,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $docs[0], $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame($before, $this->assignments->entryLineDimensions($this->supplier, $payment));
    }

    /** Vrácení akce nad uhrazeným dokladem vrátí i řádky úhrady, i s hodnotou uzavřenou až po akci a s nově povinným typem. */
    #[DataProvider('paidRestores')]
    public function testBulkActionOverPaidDocumentCanBeReverted(bool $hadKind, bool $onItems = false, bool $manual = false, bool $inHeader = false, bool $oldSnapshot = false): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        [$old, $new] = [$this->kind('K1'), $this->kind('K2')];
        [$invoice, $entries] = $this->taken(1);
        $this->pdo->prepare('INSERT INTO cash_registers (supplier_id, name) VALUES (?, "Pokladna J6")')->execute([$this->supplier]);
        $this->pdo->prepare('INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, issue_date, description, total_amount, invoice_id) VALUES (?, ?, "in", "invoice_payment", "2026-06-02", "Úhrada", 120, ?)')
            ->execute([$this->supplier, (int) $this->pdo->lastInsertId(), $invoice]);
        $cash = (int) $this->pdo->lastInsertId();
        $payment = $this->post($invoice, 'cash', $cash, [['211', 'debit'], ['311', 'credit']]);
        $receivable = function () use ($payment): array {
            $stmt = $this->pdo->prepare('SELECT id FROM journal_entry_lines WHERE entry_id = ? AND account_id = ?');
            $stmt->execute([$payment, $this->accounts['311']]);
            return $this->assignments->entryLineDimensions($this->supplier, $payment)[(int) $stmt->fetchColumn()] ?? [];
        };
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$activity => $main] + ($hadKind ? [$kindType => $old] : []), $onItems ? [1 => [$kindType => $old]] : []);
        if ($manual) {
            $line = (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id = {$payment} AND account_id = {$this->accounts['311']}")->fetchColumn();
            $this->dimensions->saveEntryLines($this->supplier, $payment, [$line => $receivable() + [$kindType => $old]]);
            // Doklad nese stejnou hodnotu jako úhrada: vrácení nesmí původ přepsat na doklad.
            if ($inHeader) $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main, $kindType => $old], []);
        }
        $origins = $this->assignments->entryLineOrigins($this->supplier, $payment);
        $before = $receivable();
        self::assertSame($hadKind || $manual ? $old : null, $before[$kindType] ?? null);
        $done = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $kindType, 'mode' => 'set', 'value_id' => $new]], 'document', false);
        self::assertSame($new, $receivable()[$kindType] ?? null);
        if ($hadKind) $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$old]);
        else (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => $kindType, 'account_mask' => '311', 'enforcement' => 'error', 'default_value_id' => null,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);

        if ($oldSnapshot) {
            // Starší snímek úhradu nenese a vrácení by jí povinný druh odebralo.
            $shape = static fn (array $rows): array => array_values(array_filter(array_map(static fn (array $row): array => array_diff_key($row, ['payments' => 1]), $rows), static fn (array $row): bool => empty($row['cascade'])));
            try {
                $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $shape($done['before']), $done['fingerprint_after'], $shape($done['after']));
                self::fail('Povinná hodnota úhrady se nesmí tiše odebrat.');
            } catch (DimensionException $e) {
                self::assertSame('dimension_required', $e->errorCode);
            }
            self::assertSame($new, $receivable()[$kindType] ?? null);
            return;
        }

        $restored = $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $done['before'], $done['fingerprint_after'], $done['after']);

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame($before, $receivable());
        self::assertEquals($origins, $this->assignments->entryLineOrigins($this->supplier, $payment));
    }

    /** @return array<string,array{0:bool,1?:bool,2?:bool,3?:bool,4?:bool}> */
    public static function paidRestores(): array
    {
        return ['uzavřená hodnota' => [true], 'nově povinný typ' => [false], 'nově povinný typ, který měla jen položka' => [false, true], 'povinný typ zadaný na úhradě v deníku' => [false, false, true],
            'stejný typ na úhradě i dokladu' => [false, false, true, true], 'starší snímek' => [false, false, false, false, true]];
    }

    /** Druh, který má položka na dokladu, zůstane řádku i s Činností, kterou po výměně střediska dalo pravidlo. */
    public function testKindOfItemSurvivesActivityFromRule(): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        [$first, $second] = [$this->kind('K1'), $this->kind('K2')];
        $implications->set($this->supplier, $old, $main, $this->actor);
        $this->activityDefault($economic);
        [$invoice, $entries] = $this->taken(1);
        $module = ['origin' => 'module', 'ref' => 'taken_over'];
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => $main, $kindType => $first],
            [$types['cost_center'] => $module, $activity => ['origin' => 'derived', 'ref' => 'implication:' . $old], $kindType => $module]);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $old], [1 => [$kindType => $first], 2 => [$kindType => $second]]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);

        self::assertEquals([$types['cost_center'] => $new, $activity => $economic, $kindType => $first], $this->revenueLine($entries[0]));
    }

    /** Snímek akce z doby před evidencí původu: hodnotě, kterou určuje doklad, zůstane po vrácení původ z dokladu. */
    #[DataProvider('oldSnapshotActivities')]
    public function testRestoreFromSnapshotWithoutOriginsTakesOriginFromDocument(bool $derived): void
    {
        [$types, $center, , $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        if ($derived) $implications->set($this->supplier, $center, $main, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $derived ? [$types['cost_center'] => $center] : [$activity => $main], []);
        $was = $this->revenueLine($entries[0]);
        self::assertSame($main, $was[$activity] ?? null);
        $done = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $activity, 'mode' => 'set', 'value_id' => $economic]], 'document', false);
        self::assertSame($economic, $this->revenueLine($entries[0])[$activity] ?? null);

        $target = array_map(static fn (array $row): array => array_diff_key($row, ['origins' => 1, 'split_origins' => 1]), $done['before']);
        $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $target, $done['fingerprint_after']);

        self::assertSame($was, $this->revenueLine($entries[0]));
        self::assertSame($derived ? 'derived' : 'explicit', $this->assignments->entryLineOrigins($this->supplier, $entries[0])[$this->revenueLineId($entries[0])][$activity]['origin']);
    }

    /** @return array<string,array{0:bool}> */
    public static function oldSnapshotActivities(): array
    {
        return ['zadaná na dokladu' => [false], 'odvozená ze střediska' => [true]];
    }

    /** Hodnotu uzavřenou až po hromadné akci vrácení řádku dá zpět, na dokladu i v deníku. */
    #[DataProvider('restorePaths')]
    public function testRestoreReturnsValueClosedAfterAction(bool $journal): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        $main = (int) $this->catalog['activity']['values']['main'];
        [$types, $center, $other] = $this->centers();
        [$old, $new] = [$this->kind('K1'), $this->kind('K2')];
        [$invoice, $entries] = $this->taken(1);
        $before = [$types['cost_center'] => $center, $activity => $main, $kindType => $old];
        ksort($before);
        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, $before, []);
        $changes = [['type_id' => $kindType, 'mode' => 'set', 'value_id' => $new], ['type_id' => $types['cost_center'], 'mode' => 'set', 'value_id' => $other]];
        $done = $journal ? $this->dimensions->bulkPatchEntryLines($this->supplier, $entries[0], $changes, ['602'], false)
            : $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, $changes, 'document', false);
        self::assertSame($new, $this->revenueLine($entries[0])[$kindType] ?? null);
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id IN (?, ?)')->execute([$old, $center]);

        $restored = $journal ? $this->dimensions->bulkRestoreEntryLines($this->supplier, $entries[0], $done['before'], $done['fingerprint_after'])
            : $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $done['before'], $done['fingerprint_after']);

        self::assertSame($done['fingerprint_before'], $restored['fingerprint_after']);
        self::assertSame($before, $this->revenueLine($entries[0]));
    }

    /** Vrácení nesahá na řádek, který snímek neobsahuje. */
    public function testRestoreSkipsLineMissingInSnapshot(): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        [$invoice, $entries] = $this->taken(2);
        foreach ($entries as $entry) $this->stamp($entry, [$activity => $main]);
        $done = $this->dimensions->bulkPatchDocument($this->supplier, 'invoice', $invoice, [['type_id' => $activity, 'mode' => 'set', 'value_id' => $economic]], 'document', false);
        $skipped = $this->revenueLineId($entries[1]);
        $target = array_values(array_filter($done['before'], static fn (array $row): bool => (int) ($row['line_id'] ?? 0) !== $skipped));

        $this->dimensions->bulkRestoreDocument($this->supplier, 'invoice', $invoice, $target, $done['fingerprint_after']);

        self::assertSame([[$activity => $main], [$activity => $economic]], array_map($this->revenueLine(...), $entries));
    }

    /** @return array<string,array{0:bool}> */
    public static function restorePaths(): array
    {
        return ['doklad' => [false], 'deník' => [true]];
    }

    /** Činnost, kterou položkám dávají jejich střediska různě, řádku nedoplní pravidlo a uložení jiné dimenze projde. */
    #[DataProvider('impliedActivities')]
    public function testActivityImpliedDifferentlyByItemsStaysEmpty(?string $rule): void
    {
        [$types, $first, $second, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        $default = (int) $this->dimensions->createValue($this->supplier, $types['cost_center'], ['code' => 'R9', 'name' => 'R9'])['id'];
        foreach ([$first => $main, $second => $economic, $default => $main] as $center => $target) $implications->set($this->supplier, $center, $target, $this->actor);
        if ($rule === 'activity') $this->activityDefault($main);
        if ($rule === 'center') {
            (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => $types['cost_center'], 'account_mask' => '6', 'enforcement' => 'none', 'default_value_id' => $default,
                'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
        }
        $projectType = (int) $this->pdo->query("SELECT id FROM dimension_types WHERE supplier_id = {$this->supplier} AND id = " . (int) $types['project'])->fetchColumn();
        $project = (int) $this->dimensions->createValue($this->supplier, $projectType, ['code' => 'RP', 'name' => 'RP'])['id'];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], []);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [], [1 => [$types['cost_center'] => $first], 2 => [$types['cost_center'] => $second]]);

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$projectType => $project], null);

        self::assertSame([$projectType => $project], $this->revenueLine($entries[0]));
        self::assertFalse($result['restamp']['needs_repost']);
    }

    /** @return array<string,array{0:?string}> */
    public static function impliedActivities(): array
    {
        return ['bez pravidla' => [null], 'výchozí Činnost' => ['activity'], 'výchozí středisko' => ['center']];
    }

    /** Činnost odvozená z nahrazeného střediska nezůstane, nese-li ji jen položka s jiným střediskem. */
    public function testChangedCenterDropsActivityOfItemWithOwnCenter(): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        $own = (int) $this->dimensions->createValue($this->supplier, $types['cost_center'], ['code' => 'R3', 'name' => 'R3'])['id'];
        $implications->set($this->supplier, $old, $main, $this->actor);
        $implications->set($this->supplier, $new, $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $old],
            [1 => [$types['cost_center'] => $own, $activity => $main], 2 => [$activity => $economic]]);

        $result = $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);

        self::assertEquals([$types['cost_center'] => $new, $activity => $economic], $this->revenueLine($entries[0]));
        self::assertTrue($result['restamp']['needs_repost']);
    }

    /** Činnost, kterou položky určují různě, výměna střediska v hlavičce na společném řádku tiše nezmění. */
    public function testChangedCenterKeepsActivityThatItemsSetDifferently(): void
    {
        [$types, $old, $new, $implications] = $this->centers();
        $activity = (int) $this->catalog['activity']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        $implications->set($this->supplier, $old, $main, $this->actor);
        $implications->set($this->supplier, $new, $economic, $this->actor);
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$types['cost_center'] => $old, $activity => $main], [$activity => ['origin' => 'derived', 'ref' => 'implication:' . $old]]);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $old], [1 => [$activity => $main], 2 => [$activity => $economic]]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$types['cost_center'] => $new], null);

        self::assertEquals([$types['cost_center'] => $new, $activity => $main], $this->revenueLine($entries[0]));
    }

    /** Druh činnosti, který položky určují různě, změna Činnosti v hlavičce nenahradí; druh, který nezná ani doklad, odejde s původní Činností. */
    #[DataProvider('kindsOnDocument')]
    public function testChangedActivityKeepsOnlyKindSetByItems(bool $onDocument): void
    {
        $activity = (int) $this->catalog['activity']['id'];
        $kindType = (int) $this->catalog['activity_kind']['id'];
        ['main' => $main, 'economic' => $economic] = array_map(intval(...), $this->catalog['activity']['values']);
        [$k1, $k2, $k3] = [$this->kind('KD1'), $this->kind('KD2'), $this->kind('KD3')];
        $regime = (int) $this->catalog['tax_regime']['id'];
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], [$activity => $main, $kindType => $onDocument ? $k1 : $k3, $regime => (int) $this->catalog['tax_regime']['values']['exempt']]);
        $this->splitItems($invoice);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, [$activity => $main], [1 => [$kindType => $k1], 2 => [$kindType => $k2]]);

        $this->dimensions->saveDocument($this->supplier, 'invoice', $invoice, [$activity => $economic], null);

        self::assertEquals([$activity => $economic] + ($onDocument ? [$kindType => $k1] : []), $this->revenueLine($entries[0]));
    }

    /** @return array<string,array{0:bool}> */
    public static function kindsOnDocument(): array
    {
        return ['druh z položky' => [true], 'druh mimo doklad' => [false]];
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

    /** Uzavřená hodnota z hlavičky neblokuje ani první zúčtování zálohy, které žádný řádek nenahrazuje. */
    public function testAddedLinesMayCarryClosedValueOfDocument(): void
    {
        $cell = $this->cell($this->kind('ADV'));
        [$invoice, $entries] = $this->taken(1);
        $this->stamp($entries[0], $cell);
        $this->assignments->replaceDocumentDimensions($this->supplier, 'invoice', $invoice, $cell, []);
        $entry = $this->repost($invoice, 1);
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id = ?')->execute([$cell[(int) $this->catalog['activity_kind']['id']]]);
        $state = $this->pdo->query("SELECT row_version, (SELECT COUNT(*) FROM journal_entry_lines l WHERE l.entry_id = e.id) AS line_count FROM journal_entries e WHERE e.id = {$entry}")->fetch(PDO::FETCH_ASSOC);

        $container = Bootstrap::buildContainer();
        $container->set(Connection::class, $this->db);
        $container->get(\MyInvoice\Service\Accounting\PostingService::class)->replaceEntryLines($this->supplier, 'invoice', $invoice, (int) $state['row_version'], [],
            [['account_code' => '311', 'side' => 'debit', 'amount' => 50.0], ['account_code' => '311', 'side' => 'credit', 'amount' => 50.0]], ['user_id' => $this->actor]);

        self::assertSame((int) $state['line_count'] + 2, (int) $this->pdo->query("SELECT COUNT(*) FROM journal_entry_lines WHERE entry_id = {$entry}")->fetchColumn());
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

    private function activityDefault(int $value): void
    {
        (new DimensionRuleRepository($this->db))->create($this->supplier, ['dimension_type_id' => (int) $this->catalog['activity']['id'], 'account_mask' => '6', 'enforcement' => 'none', 'default_value_id' => $value,
            'default_from_card' => false, 'valid_from' => null, 'valid_to' => null, 'is_active' => true, 'note' => null]);
    }

    /** Dvě položky místo jedné; zaúčtovaný výnosový řádek zůstane společný. */
    private function splitItems(int $invoice): void
    {
        $this->pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$invoice]);
        $vat = (int) $this->pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $item = $this->pdo->prepare('INSERT INTO invoice_items (invoice_id, description, quantity, unit, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
            total_without_vat, total_vat, total_with_vat, order_index) VALUES (?, "Položka", 1, "ks", ?, ?, 0, ?, 0, ?, ?)');
        foreach ([80, 40] as $i => $amount) $item->execute([$invoice, $amount, $vat, $amount, $amount, $i]);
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

    /** @param list<array{0:string,1:string}> $lines */
    private function post(int $invoice, string $source = 'invoice', ?int $sourceId = null, array $lines = [['311', 'debit'], ['602', 'credit']]): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries (supplier_id,period_id,entry_date,source_type,source_id) VALUES (?,?,'2026-06-01',?,?)")
            ->execute([$this->supplier, $this->period, $source, $sourceId ?? $invoice]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ($lines as $no => [$account, $side]) {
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
