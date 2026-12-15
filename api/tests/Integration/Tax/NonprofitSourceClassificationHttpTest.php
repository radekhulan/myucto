<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFindingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Hromadné doplnění členění podkladů daňového posouzení (J6): náhled, výslovné potvrzení,
 * doložený původ s odkazem na rozhodnutí, filtr, pravidla dimenzí a zámky období.
 * Syntetický spolek, rok 2025.
 */
final class NonprofitSourceClassificationHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $actor;
    private int $period;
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
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po',dimensions_enabled=1 WHERE id=?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2025-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'KULTURA', 'Syntetický druh kultura']);
        $this->kind = (int) $this->pdo->lastInsertId();
        foreach (['221' => 'asset', '518' => 'expense', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testBulkDecisionClearsFindingsWithDocumentedOriginAndKeepsDocumentedValues(): void
    {
        $revenue = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        $revenue2 = $this->entry('2025-03-01', '602', 'credit', 'invoice', []);
        // Činnost bez doloženého původu (převzatá historie): stejná hodnota dostane jen původ.
        $expense = $this->entry('2025-04-01', '518', 'debit', 'manual', ['activity' => ['main', 'unknown']]);
        // Plně doložený řádek s jiným zařazením rozhodnutí nepřebije.
        $documented = $this->entry('2025-05-01', '518', 'debit', 'manual',
            ['activity' => ['main', 'explicit'], 'activity_kind' => [null, 'explicit'], 'tax_regime' => ['exempt', 'explicit']]);
        self::assertSame(3, $this->findingLines(), 'Výchozí stav: tři řádky se zjištěním.');

        $body = $this->body();
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(3, $preview['line_count']);
        self::assertSame(['set' => 2, 'replace' => 0, 'document' => 1, 'from_rule' => 0, 'derived' => 0, 'kept' => 0], $preview['by_axis']['activity']);
        self::assertSame(3, $preview['by_axis']['activity_kind']['set']);
        self::assertSame(3, $preview['by_axis']['tax_regime']['set']);
        self::assertNull($preview['blocked']);
        self::assertSame(3, $this->findingLines(), 'Náhled nic nezapíše.');

        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Syntetické rozhodnutí']);
        self::assertSame(422, $status, 'Bez výslovného potvrzení se nic neprovede.');
        self::assertSame('nonprofit_source_classification_confirm', $error['error']['code']);
        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => '  ', 'confirm' => true]);
        self::assertSame(422, $status, 'Rozhodnutí potřebuje odůvodnění.');
        [$status, $error] = $this->http('POST', '/source-classification', $body + ['plan_hash' => str_repeat('0', 64), 'reason' => 'x', 'confirm' => true]);
        self::assertSame(409, $status, 'Plán jiný než v náhledu se neprovede.');
        self::assertSame('nonprofit_source_classification_changed', $error['error']['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?', [$this->supplier]));

        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Syntetické rozhodnutí', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(3, $result['changed_lines']);
        self::assertSame(1, $result['documented_assignments']);
        self::assertSame(0, $result['skipped_lines']);
        self::assertSame(0, $this->findingLines(), 'Po rozhodnutí podklady nemají zjištění.');

        $reference = 'j6_bulk:' . $result['batch_id'];
        foreach ([$revenue, $revenue2, $expense] as $entry) {
            foreach ($this->assignments($entry) as $axis => $assignment) {
                self::assertSame(['explicit', $reference], [$assignment['assignment_origin'], $assignment['assignment_origin_ref']], $axis);
            }
            self::assertCount(3, $this->assignments($entry));
        }
        self::assertSame($this->catalog['activity']['values']['main'], (int) $this->assignments($expense)['activity']['dimension_value_id']);
        $kept = $this->assignments($documented);
        self::assertSame($this->catalog['tax_regime']['values']['exempt'], (int) $kept['tax_regime']['dimension_value_id']);
        self::assertNull($kept['tax_regime']['assignment_origin_ref'], 'Doložené rozhodnutí zůstalo beze změny.');

        $batch = $this->pdo->query('SELECT * FROM nonprofit_source_classification_batches WHERE id=' . (int) $result['batch_id'])->fetch(PDO::FETCH_ASSOC);
        self::assertSame('Syntetické rozhodnutí', $batch['reason']);
        self::assertSame($this->actor, (int) $batch['created_by']);
        self::assertSame(3, json_decode((string) $batch['result'], true)['changed_lines']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM activity_log WHERE supplier_id=? AND action='nonprofit_tax.source_classification'", [$this->supplier]));
        [$status, $history] = $this->http('GET', '/source-classification', [], ['accounting' => 1]);
        self::assertSame(200, $status);
        self::assertSame([$result['batch_id']], array_column($history['items'], 'id'));
    }

    public function testFilterSelectsAccountSourceAndDateAndRulesWinOverChosenValue(): void
    {
        $invoice = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        $late = $this->entry('2025-11-01', '602', 'credit', 'invoice', []);
        $manual = $this->entry('2025-02-01', '602', 'credit', 'manual', []);
        $expense = $this->entry('2025-02-01', '518', 'debit', 'invoice', []);
        $this->pdo->prepare("INSERT INTO dimension_account_rules(supplier_id,dimension_type_id,account_mask,enforcement,default_value_id,default_from_card,is_active)
            VALUES(?,?,'602','none',?,0,1)")->execute([$this->supplier, $this->catalog['tax_regime']['id'], $this->catalog['tax_regime']['values']['out_of_scope']]);
        $rule = (int) $this->pdo->lastInsertId();

        $body = $this->body(['accounts' => ['602'], 'source_types' => ['invoice'], 'date_to' => '2025-06-30']) + ['apply_rules' => true];
        [, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(1, $preview['line_count'], json_encode($preview));
        self::assertSame(1, $preview['by_axis']['tax_regime']['from_rule']);
        self::assertTrue($preview['rules_available']);
        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Jen faktury 602', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));

        $assigned = $this->assignments($invoice);
        self::assertSame($this->catalog['tax_regime']['values']['out_of_scope'], (int) $assigned['tax_regime']['dimension_value_id'], 'Pravidlo účtu má přednost.');
        self::assertSame(['rule_default', 'j6_bulk:' . $result['batch_id'] . ':rule:' . $rule],
            [$assigned['tax_regime']['assignment_origin'], $assigned['tax_regime']['assignment_origin_ref']]);
        self::assertSame('explicit', $assigned['activity_kind']['assignment_origin']);
        foreach ([$late, $manual, $expense] as $entry) self::assertSame([], $this->assignments($entry), 'Řádky mimo filtr se nemění.');

        [$status, $error] = $this->http('POST', '/source-classification/preview', $this->body(['date_from' => '2024-12-01']));
        self::assertSame(422, $status, 'Rozsah mimo období.');
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['filter' => [], 'values' => []]);
        self::assertSame(422, $status, 'Bez hodnot a pravidel není co rozhodnout.');
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['values' => ['tax_regime' => $this->catalog['activity']['values']['main']]]);
        self::assertSame('nonprofit_source_classification_value', $error['error']['code'], 'Hodnota jiné osy.');
    }

    public function testClosedPeriodIsRefusedWithReasonAndNothingChanges(): void
    {
        $entry = $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        [, $preview] = $this->http('POST', '/source-classification/preview', $this->body());
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        [$status, $closed] = $this->http('POST', '/source-classification/preview', $this->body());
        self::assertSame(200, $status);
        self::assertSame('period_not_open', $closed['blocked']['code'], 'Náhled řekne, proč rozhodnutí nepůjde provést.');
        [$status, $error] = $this->http('POST', '/source-classification', $this->body() + ['plan_hash' => $preview['plan_hash'], 'reason' => 'x', 'confirm' => true]);
        self::assertSame(409, $status);
        self::assertSame('period_not_open', $error['error']['code']);
        self::assertSame([], $this->assignments($entry));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?', [$this->supplier]));
    }

    public function testSessionOnlyAndNeedsAccountingWrite(): void
    {
        $this->entry('2025-02-01', '602', 'credit', 'invoice', []);
        [$status, $body] = $this->http('POST', '/source-classification/preview', $this->body(), auth: 'bearer');
        self::assertSame(403, $status);
        self::assertSame('nonprofit_tax_session_only', $body['error']['code']);
        [$status] = $this->http('POST', '/source-classification/preview', $this->body(), ['accounting' => 1]);
        self::assertSame(403, $status, 'Čtení účetnictví nestačí.');
        $middleware = new \ReflectionClassConstant(\MyInvoice\Middleware\ApiScopeMiddleware::class, 'BEARER_SESSION_ONLY');
        self::assertNotEmpty(array_filter($middleware->getValue(), fn (string $pattern): bool =>
            preg_match($pattern, '/api/accounting/periods/' . $this->period . '/nonprofit-tax/source-classification') === 1));
        foreach (['/source-classification', '/source-classification/preview'] as $path) {
            $policy = (new \MyInvoice\Security\RoutePermissionMap())->match('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-tax' . $path);
            self::assertSame(['accounting', \MyInvoice\Security\AccessLevel::WRITE], [$policy?->key, $policy?->minimum], $path);
        }
    }

    public function testDeriveModeFillsActivityFromCostCenterImplications(): void
    {
        $dimensions = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionService::class);
        $center = $dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        $hc = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'HC', 'name' => 'Hlavní'], $this->actor)['id'];
        $vc = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'VC', 'name' => 'Vedlejší'], $this->actor)['id'];
        $none = (int) $dimensions->createValue($this->supplier, $center, ['code' => 'XX', 'name' => 'Bez implikace'], $this->actor)['id'];
        [$status, $error] = $this->http('POST', '/source-classification/preview', ['filter' => [], 'values' => [], 'mode' => 'derive']);
        self::assertSame(422, $status, 'Bez implikací není z čeho odvodit.');
        self::assertSame('nonprofit_source_classification_no_implications', $error['error']['code']);

        $implications = $this->container->get(\MyInvoice\Service\Accounting\Dimension\DimensionImplicationService::class);
        $main = $this->catalog['activity']['values']['main'];
        $economic = $this->catalog['activity']['values']['economic'];
        $implications->set($this->supplier, $hc, $main, $this->actor);
        $implications->set($this->supplier, $vc, $economic, $this->actor);

        $single = $this->entry('2025-02-01', '518', 'debit', 'manual', []);
        $this->lineDimension($single, $center, $vc);
        $split = $this->entry('2025-03-01', '518', 'debit', 'manual', []);
        foreach ([$hc, $vc] as $value) {
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimension_splits(supplier_id,line_id,dimension_type_id,dimension_value_id,share) VALUES(?,?,?,?,0.5)')
                ->execute([$this->supplier, $this->line($split), $center, $value]);
        }
        $without = $this->entry('2025-04-01', '518', 'debit', 'manual', []);
        $this->lineDimension($without, $center, $none);

        $body = ['filter' => [], 'values' => [], 'mode' => 'derive'];
        [$status, $preview] = $this->http('POST', '/source-classification/preview', $body);
        self::assertSame(200, $status, json_encode($preview));
        self::assertSame(['set' => 2, 'replace' => 0, 'document' => 0, 'from_rule' => 0, 'derived' => 2, 'kept' => 1], $preview['by_axis']['activity']);
        [$status, $result] = $this->http('POST', '/source-classification', $body + ['plan_hash' => $preview['plan_hash'], 'reason' => 'Odvození ze střediska', 'confirm' => true]);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(2, $result['changed_lines']);

        $assigned = $this->assignments($single)['activity'];
        self::assertSame([$economic, 'derived', 'j6_bulk:' . $result['batch_id'] . ':implication:' . $vc],
            [(int) $assigned['dimension_value_id'], $assigned['assignment_origin'], $assigned['assignment_origin_ref']]);
        $stmt = $this->pdo->prepare('SELECT dimension_value_id, share, assignment_origin FROM journal_entry_line_dimension_splits WHERE line_id=? AND dimension_type_id=? ORDER BY dimension_value_id');
        $stmt->execute([$this->line($split), $this->catalog['activity']['id']]);
        self::assertSame([[$main, 0.5, 'derived'], [$economic, 0.5, 'derived']],
            array_map(static fn (array $r): array => [(int) $r['dimension_value_id'], round((float) $r['share'], 6), $r['assignment_origin']], $stmt->fetchAll(PDO::FETCH_ASSOC)));
        self::assertSame([], array_intersect_key($this->assignments($without), ['activity' => true]), 'Středisko bez implikace zůstane k rozhodnutí.');
    }

    /** @return array<string,mixed> */
    private function body(array $filter = []): array
    {
        return ['filter' => $filter, 'values' => ['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
            'tax_regime' => $this->catalog['tax_regime']['values']['subject']]];
    }

    private function findingLines(): int
    {
        return $this->container->get(J6SourceFindingService::class)->summary($this->supplier, $this->period)['line_count'];
    }

    /**
     * Zaúčtovaný zápis: výsledkový řádek + 221. $axes = osa => [sémantický klíč nebo null pro druh činnosti, původ].
     *
     * @param array<string,array{0:?string,1:string}> $axes
     */
    private function entry(string $date, string $account, string $side, string $source, array $axes): int
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,?,?,NOW())')
            ->execute([$this->supplier, $this->period, $date, $source, 'Syntetický zápis']);
        $entry = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,?,100),(?,?,2,?,?,100)')
            ->execute([$this->supplier, $entry, $this->accounts[$account], $side, $this->supplier, $entry, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit']);
        $line = (int) $this->scalar('SELECT id FROM journal_entry_lines WHERE entry_id=? AND line_no=1', [$entry]);
        foreach ($axes as $axis => [$semantic, $origin]) {
            $value = $semantic === null ? $this->kind : $this->catalog[$axis]['values'][$semantic];
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,?)')
                ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value, $origin]);
        }
        return $entry;
    }

    /** @return array<string,array<string,mixed>> osa => přiřazení výsledkového řádku zápisu */
    private function assignments(int $entry): array
    {
        $stmt = $this->pdo->prepare('SELECT t.system_key, d.dimension_value_id, d.assignment_origin, d.assignment_origin_ref FROM journal_entry_lines l
            JOIN journal_entry_line_dimensions d ON d.line_id=l.id JOIN dimension_types t ON t.id=d.dimension_type_id
            WHERE l.entry_id=? AND l.line_no=1 AND t.system_key IS NOT NULL');
        $stmt->execute([$entry]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'system_key');
    }

    private function line(int $entry): int
    {
        return (int) $this->scalar('SELECT id FROM journal_entry_lines WHERE entry_id=? AND line_no=1', [$entry]);
    }

    private function lineDimension(int $entry, int $typeId, int $valueId): void
    {
        $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id) VALUES(?,?,?,?)')
            ->execute([$this->supplier, $this->line($entry), $typeId, $valueId]);
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function http(string $method, string $path, array $body = [], array $permissions = ['accounting' => 2], string $auth = 'session'): array
    {
        $app = \Slim\Factory\AppFactory::create(new \Slim\Psr7\Factory\ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest($method, '/api/accounting/periods/' . $this->period . '/nonprofit-tax' . $path)
            ->withParsedBody($body)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(125, 'Synthetic classification', 'staff', true, $permissions))
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier);
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
