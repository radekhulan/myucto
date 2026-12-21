<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\ChartOfAccountsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Osnova 500: 346 má normální stranu credit, pohledávku nenese. Rozhoduje definice účtu platná
 * k datu zápisu: změní-li se k 1. 7. na oboustrannou (jako při přechodu na rámec 504), projde
 * pohledávka až od toho dne. Syntetická firma, období 2099.
 */
#[Group('integration')]
final class OtherItemTwoSidedAccountChart500Test extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private OtherItemService $items;
    private int $supplierId;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->items = $container->get(OtherItemService::class);
        $this->pdo = $this->db->pdo();
        $this->pdo->beginTransaction();
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->supplierId = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId, '2099-01-01');
        $container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2099, '2099-01-01', '2099-12-31');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->db)) $this->db->close();
    }

    public function testSubsidyClaimOn346StaysRejectedInChart500(): void
    {
        $stmt = $this->pdo->prepare("SELECT account_type, normal_side FROM chart_of_accounts WHERE supplier_id = ? AND account_code = '346'");
        $stmt->execute([$this->supplierId]);
        self::assertSame(['account_type' => 'liability', 'normal_side' => 'credit'], $stmt->fetch(PDO::FETCH_ASSOC));

        $this->assertRejected($this->draft('2099-01-10', '346'));
    }

    public function testDefinitionValidOnTheEntryDateDecides(): void
    {
        $definitions = new AccountDefinitionRepository($this->db);
        $id = (int) (new ChartOfAccountsRepository($this->db))->findByCode($this->supplierId, '346')['id'];
        $definitions->change($this->supplierId, $id, '2099-07-01', ['normal_side' => null],
            $definitions->stateHash($this->supplierId, $id), null, 'syntetický přechod na oboustranný účet');

        $this->assertRejected($this->draft('2099-01-10', '346'));

        $july = $this->draft('2099-07-10', '346');
        $posted = $this->items->post($this->supplierId, $july, null);
        self::assertSame('posted', $posted['status']);

        $moved = $this->draft('2099-01-10', '378');
        $this->items->post($this->supplierId, $moved, null);
        try {
            $this->items->repost($this->supplierId, $moved, ['account_code' => '346', 'counter_account_code' => '648',
                'reason' => 'Přeúčtování před změnou definice', 'entry_date' => '2099-06-15'], null);
            self::fail('K 15. 6. je 346 ještě jednostranný pasivní účet.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_account_side', $e->errorCode);
        }
        $this->items->repost($this->supplierId, $moved, ['account_code' => '346', 'counter_account_code' => '648',
            'reason' => 'Přeúčtování po změně definice', 'entry_date' => '2099-07-15'], null);
        self::assertSame('346', $this->items->get($this->supplierId, $moved)['account_code']);
    }

    public function testChartReturnsDatedDefinitionsInListAndTree(): void
    {
        $container = Bootstrap::buildContainer();
        $accounts = $container->get(ChartOfAccountsRepository::class);
        $definitions = $container->get(AccountDefinitionRepository::class);
        $id = (int) $accounts->findByCode($this->supplierId, '346')['id'];
        $definitions->change($this->supplierId, $id, '2099-07-01', ['normal_side' => null],
            $definitions->stateHash($this->supplierId, $id), null, 'syntetický přechod na oboustranný účet');

        $action = $container->get(ChartOfAccountsAction::class);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting/accounts')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId);
        $current = $action->list($request, new Response());
        self::assertSame(200, $current->getStatusCode());
        self::assertSame($accounts->listForTenant($this->supplierId, false, null, true), json_decode((string) $current->getBody(), true, flags: JSON_THROW_ON_ERROR));

        $june = $action->list($request->withQueryParams(['as_of' => '2099-06-30']), new Response());
        self::assertSame(200, $june->getStatusCode());
        $juneByCode = array_column(json_decode((string) $june->getBody(), true, flags: JSON_THROW_ON_ERROR), null, 'account_code');
        self::assertSame('credit', $juneByCode['346']['normal_side']);

        $july = $action->list($request->withQueryParams(['as_of' => '2099-07-01', 'tree' => '1']), new Response());
        self::assertSame(200, $july->getStatusCode());
        $julyByCode = array_column(json_decode((string) $july->getBody(), true, flags: JSON_THROW_ON_ERROR), null, 'account_code');
        self::assertArrayHasKey('346', $julyByCode);
        self::assertNull($julyByCode['346']['normal_side']);
        self::assertArrayHasKey('children', $julyByCode['346']);

        foreach (['2099-02-29', ['2099-07-01'], "2099-07-01\0"] as $invalid) {
            self::assertSame(422, $action->list($request->withQueryParams(['as_of' => $invalid]), new Response())->getStatusCode());
        }
    }

    private function draft(string $date, string $account): int
    {
        return (int) $this->items->create($this->supplierId, [
            'side' => 'receivable', 'kind' => 'claim', 'title' => 'Syntetický nárok na dotaci',
            'partner_name' => 'Syntetický poskytovatel', 'issued_on' => $date, 'accounting_on' => $date,
            'due_on' => '2099-12-20', 'currency' => 'CZK', 'amount' => 1200,
            'account_code' => $account, 'counter_account_code' => '648',
        ], null)['id'];
    }

    private function assertRejected(int $id): void
    {
        try {
            $this->items->post($this->supplierId, $id, null);
            self::fail('Pohledávka na jednostranném pasivním 346 nesmí projít.');
        } catch (OtherItemException $e) {
            self::assertSame('invalid_account_side', $e->errorCode);
        }
    }
}
