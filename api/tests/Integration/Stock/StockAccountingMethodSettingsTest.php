<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockAccountingMethodAction;
use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\AccountingPeriodDeletion;
use MyInvoice\Service\Accounting\AccountingFrameworkException;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\Closing\ClosingSourceId;
use MyInvoice\Service\Accounting\UnusedAccountingPeriods;
use MyInvoice\Service\Settings\CompanyProfile\CompanyProfileException;
use MyInvoice\Service\Settings\CompanyProfile\CompanyProfileExporter;
use MyInvoice\Service\Settings\CompanyProfile\CompanyProfileImporter;
use MyInvoice\Service\Stock\StockAccountingMethod;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

final class StockAccountingMethodSettingsTest extends StockTestCase
{
    public function testSelectAForAnUnusedFiscalPeriodAndReturnToBFromNextPeriod(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        $initial = $this->state($company);
        self::assertSame('B', $initial['method']);
        self::assertSame([], $initial['history']);
        self::assertSame(['2098-07-01', '2099-07-01', '2100-07-01'], array_column($initial['open_periods'], 'starts_on'));
        self::assertSame(409, $this->change($company, '2099-07-02', 'A', $initial['revision'])[0]);
        [$status, $selected] = $this->change($company, '2099-07-01', 'A', $initial['revision']);
        self::assertSame(200, $status, json_encode($selected, JSON_UNESCAPED_UNICODE));
        self::assertSame([['starts_on' => '2099-07-01', 'method' => 'A']], array_map(static fn (array $row): array =>
            array_intersect_key($row, ['starts_on' => null, 'method' => null]), $selected['history']));
        self::assertSame('B', $selected['method']);
        $supplierResponse = $this->container->get(SettingsAction::class)->getSupplier($this->request($company, 'GET', []), new Response());
        self::assertSame('B', json_decode((string) $supplierResponse->getBody(), true)['stock_method']);
        self::assertSame('A', $this->db->pdo()->query('SELECT stock_method FROM supplier WHERE id = ' . $company)->fetchColumn());
        self::assertSame($this->userId, $selected['history'][0]['created_by']);
        self::assertSame($selected, $this->change($company, '2099-07-01', 'A', $initial['revision'])[1]);
        self::assertSame('stock_method_stale', $this->change($company, '2100-07-01', 'B', $initial['revision'])[1]['error']['code']);
        self::assertSame(200, $this->change($company, '2100-07-01', 'B', $selected['revision'])[0]);

        $pdo = $this->db->pdo();
        self::assertFalse(StockAccountingMethod::isA($pdo, $company, '2099-06-30'));
        self::assertTrue(StockAccountingMethod::isA($pdo, $company, '2099-07-01'));
        self::assertTrue(StockAccountingMethod::isA($pdo, $company, '2100-06-30'));
        self::assertFalse(StockAccountingMethod::isA($pdo, $company, '2100-07-01'));
        $audit = $pdo->prepare("SELECT user_id, payload FROM activity_log WHERE supplier_id = ? AND action = 'stock.accounting_method_changed' ORDER BY id");
        $audit->execute([$company]);
        $changes = $audit->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame([$this->userId, $this->userId], array_column($changes, 'user_id'));
        self::assertSame(['A', 'B'], array_map(static fn (array $row): string => json_decode($row['payload'], true)['method'], $changes));
        self::assertSame('B', $pdo->query('SELECT stock_method FROM supplier WHERE id = ' . $company)->fetchColumn());
    }

    public function testChangeRejectsOtherCompanyAndInsufficientRights(): void
    {
        $company = $this->createSupplier('double_entry');
        $other = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        $revision = $this->state($company)['revision'];
        self::assertSame(403, $this->change($company, '2099-07-01', 'A', $revision, access: AccessLevel::READ)[0]);
        self::assertSame('supplier_context_changed', $this->change($company, '2099-07-01', 'A', $revision, $other)[1]['error']['code']);
        self::assertSame([], $this->state($company)['history']);
        self::assertSame([], $this->state($other)['history']);
    }

    public function testMethodChangeRequiresPreviewEvenWithoutOptions(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        $initial = $this->state($company);
        [$status, $response] = $this->change($company, '2099-07-01', 'A', $initial['revision'], withPreview: false);
        self::assertSame(409, $status);
        self::assertSame('stock_method_preview_stale', $response['error']['code']);
        self::assertSame($initial, $this->state($company));
    }

    public function testCancellingPlannedMethodRemovesPeriodDependency(): void
    {
        $company = $this->createSupplier('double_entry');
        [, , $futurePeriod] = $this->createPeriods($company);
        $initial = $this->state($company);
        [$status, $planned] = $this->change($company, '2100-07-01', 'A', $initial['revision']);
        self::assertSame(200, $status);
        $periods = $this->container->get(AccountingPeriodRepository::class);
        $deletion = $this->container->get(AccountingPeriodDeletion::class);
        self::assertFalse($deletion->deletableMap($company, $periods->listForTenant($company))[$futurePeriod]);

        [$status, $response] = $this->change($company, '2100-07-01', 'B', $planned['revision'], withPreview: false);
        self::assertSame(409, $status);
        self::assertSame('stock_method_preview_stale', $response['error']['code']);
        self::assertSame($planned, $this->state($company));
        [$status, $cancelled] = $this->change($company, '2100-07-01', 'B', $planned['revision']);
        self::assertSame(200, $status);
        self::assertSame([], $cancelled['history']);
        self::assertFalse(StockAccountingMethod::isA($this->db->pdo(), $company, '2100-07-01'));
        self::assertSame('B', $this->db->pdo()->query('SELECT stock_method FROM supplier WHERE id = ' . $company)->fetchColumn());
        self::assertSame([], $this->container->get(UnusedAccountingPeriods::class)->blocking($company));
        self::assertTrue($deletion->deletableMap($company, $periods->listForTenant($company))[$futurePeriod]);
        $period = $periods->findById($company, $futurePeriod);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $deletion->delete($company, $futurePeriod, (int) $period['row_version']);
            self::assertNull($periods->findById($company, $futurePeriod));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testCancellingPlannedReturnToBContinuesHistoricalA(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        [$status, $selected] = $this->change($company, '2099-07-01', 'A', $this->state($company)['revision']);
        self::assertSame(200, $status);
        [$status, $planned] = $this->change($company, '2100-07-01', 'B', $selected['revision']);
        self::assertSame(200, $status);
        self::assertSame(['A', 'B'], array_column($planned['history'], 'method'));

        [$status, $cancelled] = $this->change($company, '2100-07-01', 'A', $planned['revision']);
        self::assertSame(200, $status);
        self::assertSame($selected['history'], $cancelled['history']);
        self::assertTrue(StockAccountingMethod::isA($this->db->pdo(), $company, '2100-07-01'));
    }

    public function testFutureStockMovementsAndLockedPeriodsBlockTransition(): void
    {
        $company = $this->createSupplier('double_entry');
        [, , $futurePeriod] = $this->createPeriods($company);
        $revision = $this->state($company)['revision'];
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE accounting_periods SET status = 'closing' WHERE id = ?")->execute([$futurePeriod]);
        self::assertSame('stock_method_closed_period', $this->change($company, '2099-07-01', 'A', $revision)[1]['error']['code']);
        $pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE id = ?")->execute([$futurePeriod]);
        $this->receiveStock($company, $this->warehouse($company), $this->item($company, 'FUTURE-STOCK'), '2', 50, '2100-07-05');
        self::assertSame('stock_method_stock_documents_exist', $this->change($company, '2099-07-01', 'A', $revision)[1]['error']['code']);
        self::assertSame([], $this->state($company)['history']);
    }

    public function testOpeningReleaseFromBPreventsActivationUntilRemoved(): void
    {
        $company = $this->createSupplier('double_entry');
        [$previous, $target] = $this->createPeriods($company);
        $revision = $this->state($company)['revision'];
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, description, source_type, source_id, posted_at)
            VALUES (?, ?, '2099-07-01', 'Počáteční stav zásob B', 'closing', ?, CURRENT_TIMESTAMP)")
            ->execute([$company, $target, ClosingSourceId::stockOpening($previous)]);
        $release = (int) $pdo->lastInsertId();
        self::assertSame('stock_method_b_opening_posted', $this->change($company, '2099-07-01', 'A', $revision)[1]['error']['code']);
        $pdo->prepare('DELETE FROM journal_entries WHERE id = ?')->execute([$release]);
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, description, source_type, source_id, posted_at)
            VALUES (?, ?, '2099-07-01', 'Otevření rozvahy', 'opening', ?, CURRENT_TIMESTAMP)")->execute([$company, $target, $target]);
        self::assertSame(200, $this->change($company, '2099-07-01', 'A', $revision)[0]);
    }

    public function testReturnToBRequiresOpeningUnderTheNewMethod(): void
    {
        $company = $this->createSupplier('double_entry');
        [, , $target] = $this->createPeriods($company);
        $initial = $this->state($company);
        [$status, $selected] = $this->change($company, '2099-07-01', 'A', $initial['revision']);
        self::assertSame(200, $status);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO journal_entries (supplier_id, period_id, entry_date, description, source_type, source_id, posted_at)
            VALUES (?, ?, '2100-07-01', 'Otevření rozvahy za A', 'opening', ?, CURRENT_TIMESTAMP)")
            ->execute([$company, $target, $target]);
        self::assertSame('stock_method_a_opening_posted', $this->change($company, '2100-07-01', 'B', $selected['revision'])[1]['error']['code']);
    }

    public function testPeriodLockConflictReturnsRetryAndDoesNotSavePartialTransition(): void
    {
        $company = $this->createSupplier('double_entry');
        [, $target] = $this->createPeriods($company);
        $initial = $this->state($company);
        $config = $this->container->get(Config::class);
        $blocker = Connection::withoutSharedTestConnection(static fn (): Connection => new Connection($config))->pdo();
        $blocker->beginTransaction();
        $lock = $blocker->prepare('SELECT id FROM accounting_periods WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $lock->execute([$company, $target]);
        $lock->fetchColumn();
        $pdo = $this->db->pdo();
        $timeout = (int) $pdo->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            [$status, $failure] = $this->change($company, '2099-07-01', 'A', $initial['revision']);
            self::assertSame(409, $status);
            self::assertSame('stock_method_busy', $failure['error']['code']);
            self::assertFalse($pdo->inTransaction());
            self::assertSame([], $this->state($company)['history']);
        } finally {
            $blocker->rollBack();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
        self::assertSame(200, $this->change($company, '2099-07-01', 'A', $initial['revision'])[0]);
    }

    public function testMethodAIsLimitedToDoubleEntryAndFramework500IncludingFutureChanges(): void
    {
        $taxEvidence = $this->createSupplier();
        $this->createPeriods($taxEvidence);
        self::assertSame('stock_method_accounting_required', $this->change($taxEvidence, '2099-07-01', 'A', $this->state($taxEvidence)['revision'])[1]['error']['code']);

        $company = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        $framework = $this->container->get(AccountingFrameworkService::class);
        $framework->changeFromPeriodStart($company, '2100-07-01', AccountingFrameworkService::CZ_504);
        $revision = $this->state($company)['revision'];
        self::assertSame('stock_method_framework_required', $this->change($company, '2099-07-01', 'A', $revision)[1]['error']['code']);
        $framework->changeFromPeriodStart($company, '2100-07-01', AccountingFrameworkService::CZ_500);
        self::assertSame(200, $this->change($company, '2099-07-01', 'A', $revision)[0]);
        try {
            $framework->changeFromPeriodStart($company, '2100-07-01', AccountingFrameworkService::CZ_504);
            self::fail('Nelze překrýt způsob A rámcem 504.');
        } catch (AccountingFrameworkException $e) {
            self::assertSame('stock_method_framework_locked', $e->errorCode);
        }
        $response = $this->container->get(SettingsAction::class)->updateSupplier(
            $this->request($company, 'PUT', ['stock_enabled' => false])
                ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Superadmin', 'superadmin', true, systemKey: 'superadmin')),
            new Response(),
        );
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('stock_method_mode_locked', json_decode((string) $response->getBody(), true)['error']['code']);
        $profile = $this->container->get(CompanyProfileExporter::class)->export($company, ['company']);
        $profile['sections']['company']['stock_enabled'] = false;
        try {
            $this->container->get(CompanyProfileImporter::class)->import($company, $profile, false);
            self::fail('Profil nesmí vypnout sklad používající způsob A.');
        } catch (CompanyProfileException $e) {
            self::assertSame('stock_method_mode_locked', $e->errorCode);
        }
        $blocked = $this->container->get(UnusedAccountingPeriods::class)->blocking($company);
        self::assertSame(['stock_accounting_methods'], $blocked[0]['reasons']);
    }

    public function testFifoIsIndependentOfTheAccountingMethodButCannotRevaluePostedAMovements(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->createPeriods($company);
        $date = '2099-07-01';
        $revision = $this->state($company)['revision'];
        self::assertSame(200, $this->change($company, $date, 'A', $revision)[0]);
        $fifo = $this->container->get(StockFifoAccountingService::class);
        self::assertTrue($fifo->preview($company, $date)['can_activate']);
        $warehouse = $this->warehouse($company);
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO stock_documents (supplier_id, doc_type, warehouse_id, doc_date, description, status)
            VALUES (?, 'receipt', ?, '2099-07-02', 'Příjem A', 'posted')")->execute([$company, $warehouse]);
        self::assertContains('method_a_movements', array_column($fifo->preview($company, $date)['blockers'], 'code'));
    }

    public function testTransitionPreviewIsReadOnlyAndSensitiveToStockChanges(): void
    {
        $sid = $this->createSupplier('double_entry');
        $this->createPeriods($sid);
        $action = $this->container->get(StockAccountingMethodAction::class);
        $initial = $this->state($sid);
        self::assertNotContains(true, $initial['features']);
        $input = ['supplier_id' => $sid, 'method' => 'A', 'starts_on' => '2099-07-01',
            'features' => array_replace($initial['features'], ['tax' => true]), 'revision' => $initial['revision'],
            'decision_note' => 'Směrnice 7/2099'];
        self::assertSame(403, $action->show($this->request($sid, 'GET', $input, AccessLevel::READ), new Response())->getStatusCode());
        $preview = fn () => json_decode((string) $action->show($this->request($sid, 'GET', $input), new Response())->getBody(), true);
        $save = fn (array $body) => $action->update($this->request($sid, 'PUT', $body), new Response());
        $old = $preview();
        self::assertSame(0, $old['cards']);
        $this->receiveStock($sid, $this->warehouse($sid), $this->item($sid, 'SK-1'), '3', 101.11);
        $fresh = $preview();
        self::assertTrue($fresh['provisional']);
        self::assertFalse($fresh['blocked']);
        self::assertSame(303.33, $fresh['rows'][1]['difference']);
        self::assertSame(409, $save($input + ['preview_hash' => $old['hash']])->getStatusCode());
        self::assertSame($initial, $this->state($sid));
        $response = $save($input + ['preview_hash' => $fresh['hash']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $selected = $this->state($sid);
        self::assertFalse($selected['features']['tax']);
        self::assertSame([false, true, true], array_column($selected['open_periods'], 'tax'));
        self::assertSame($input['decision_note'], $selected['history'][0]['decision_note']);
        $input['features']['analytics'] = true;
        self::assertSame(409, $save($input)->getStatusCode());
        $input['revision'] = $selected['revision'];
        self::assertSame(200, $save($input)->getStatusCode());
        self::assertSame($selected['history'], $this->state($sid)['history']);
        $input['starts_on'] = '2098-07-01';
        $input['method'] = 'B';
        $input['revision'] = $this->state($sid)['revision'];
        $input['features']['settlements'] = true;
        self::assertSame(409, $save($input)->getStatusCode());
        $input['features']['tax'] = 1;
        self::assertSame(422, $save($input)->getStatusCode());
    }

    private function createPeriods(int $company): array
    {
        $periods = $this->container->get(AccountingPeriodRepository::class);
        return [
            $periods->create($company, 2098, '2098-07-01', '2099-06-30'),
            $periods->create($company, 2099, '2099-07-01', '2100-06-30'),
            $periods->create($company, 2100, '2100-07-01', '2101-06-30'),
        ];
    }

    private function state(int $company): array
    {
        $action = $this->container->get(StockAccountingMethodAction::class);
        $response = $action->show($this->request($company, 'GET', ['supplier_id' => $company], AccessLevel::READ), new Response());
        self::assertSame(200, $response->getStatusCode());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function change(int $company, string $date, string $method, string $revision, ?int $target = null,
        AccessLevel $access = AccessLevel::WRITE, bool $withPreview = true): array
    {
        $input = ['supplier_id' => $target ?? $company, 'method' => $method, 'starts_on' => $date, 'revision' => $revision];
        $action = $this->container->get(StockAccountingMethodAction::class);
        if ($withPreview && $access === AccessLevel::WRITE && $input['supplier_id'] === $company) {
            $preview = $action->show($this->request($company, 'GET', $input, $access), new Response());
            if ($preview->getStatusCode() === 200) {
                $input['preview_hash'] = json_decode((string) $preview->getBody(), true, flags: JSON_THROW_ON_ERROR)['hash'];
            }
        }
        $response = $action->update($this->request($company, 'PUT', $input, $access), new Response());
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function request(int $company, string $method, array $input, AccessLevel $access = AccessLevel::WRITE): Request
    {
        $permissions = ['stock' => $access->value, 'accounting' => $access->value, 'settings.company.write' => $access->value];
        return (new ServerRequestFactory())->createServerRequest($method, '/api/stock/accounting-method')
            ->withQueryParams($input)->withParsedBody($input)->withAttribute('auth.effective_role', new EffectiveRole(1, 'Správce', 'staff', true, $permissions))
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company);
    }
}
