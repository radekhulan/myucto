<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Closing\ClosingAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Vstup uzávěrky, který nejde převzít beze změny, se odmítne: tichý přepis by změnil zaúčtovanou částku nebo doklad o inventuře. */
#[Group('integration')]
final class ClosingInputValidationTest extends TestCase
{
    private Connection $db;
    private ClosingAction $action;
    private int $supplier;
    private int $period;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->action = $container->get(ClosingAction::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier(company_name,street,city,zip,email,country_id,default_currency_id,default_vat_rate_id,accounting_mode)
            SELECT 'Synthetic closing input','Test 1','Test','10000','closing-input@example.com',country_id,default_currency_id,default_vat_rate_id,'double_entry' FROM supplier ORDER BY id LIMIT 1");
        $this->supplier = (int) $pdo->lastInsertId();
        $this->period = $container->get(AccountingPeriodRepository::class)->create($this->supplier, 2096, '2096-01-01', '2096-12-31');
        $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier, '2096-12-31');
        $container->get(PostingService::class)->postDocument($this->supplier, 'manual', null, [
            ['account_code' => '221', 'side' => 'debit', 'amount' => 1000.0],
            ['account_code' => '411', 'side' => 'credit', 'amount' => 1000.0],
        ], ['entry_date' => '2096-12-31', 'document_no' => 'SYN-1', 'description' => 'Syntetický vklad', 'posted' => true, 'user_id' => 1]);
        $pdo->prepare("UPDATE accounting_periods SET status='closing' WHERE id=?")->execute([$this->period]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    /** @return array{int,array<string,mixed>} */
    private function call(string $method, array $body = [], array $query = [], array $args = []): array
    {
        $version = (new AccountingPeriodRepository($this->db))->findById($this->supplier, $this->period)['row_version'];
        $request = (new ServerRequestFactory())->createServerRequest($body === [] ? 'GET' : 'POST', '/')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withQueryParams($query)
            ->withParsedBody($body + ['row_version' => $version]);
        $response = $this->action->{$method}($request, new Response(), ['id' => $this->period] + $args);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[DataProvider('badTitles')]
    public function testManualDeferredTaxTitleIsNeverDroppedOrShortened(mixed $manual): void
    {
        [$status, $body] = $this->call('deferredTaxPreview', query: ['manual' => $manual]);
        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame('validation_failed', $body['error']['code']);

        [$status] = $this->call('runStep', ['amount' => 21000, 'manual' => $manual], args: ['step' => 'deferred_tax']);
        self::assertSame(422, $status);
    }

    /** @return iterable<string,array{mixed}> */
    public static function badTitles(): iterable
    {
        yield 'nečíselná částka' => [['Rezerva' => '100 000']];
        yield 'prázdná částka' => [['Rezerva' => '']];
        yield 'nekonečno' => [['Rezerva' => '1e999']];
        yield 'bez popisu' => [[' ' => '100']];
        yield 'dlouhý popis' => [[str_repeat('ř', 191) => '100']];
        yield 'shodné popisy' => [['Rezerva' => '100', ' Rezerva' => '200']];
        yield 'místo seznamu text' => ['100'];
    }

    public function testValidManualTitlesAreKept(): void
    {
        $label = str_repeat('ř', 190);
        [$status, $body] = $this->call('deferredTaxPreview', query: ['manual' => [$label => '-1000.50', 'Opravná položka' => '300', 'Nula' => '0']]);

        self::assertSame(200, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertEquals([$label => -1000.5, 'Opravná položka' => 300.0], array_column($body['computation']['titles'], 'difference', 'label'));
    }

    #[DataProvider('badAccruals')]
    public function testSmallAssetAccrualRefusesWhatIsNotANumber(array $input): void
    {
        [$status, $body] = $this->call('smallAssetAccrualPreview', query: ['mode' => 'flat_pct'] + $input + ['pct' => '50', 'materiality_limit' => '1000']);
        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));

        [$status, $body] = $this->call('runStep', ['small_asset_accrual' => ['mode' => 'flat_pct'] + $input + ['pct' => 50, 'materiality_limit' => 1000]], args: ['step' => 'deferrals']);
        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $policy = (new AccountingPeriodRepository($this->db))->getAccrualPolicy($this->supplier, $this->period);
        self::assertNotSame('flat_pct', $policy['small_asset_accrual_mode'], 'Odmítnutý vstup nesmí změnit uložený režim.');
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function badAccruals(): iterable
    {
        yield 'procento textem' => [['pct' => 'padesát']];
        yield 'procento nad 100' => [['pct' => '101']];
        yield 'procento se znakem' => [['pct' => '50 %']];
        yield 'limit textem' => [['materiality_limit' => '10 000']];
        yield 'záporný limit' => [['materiality_limit' => '-1']];
        yield 'limit seznamem' => [['materiality_limit' => ['1000']]];
    }

    #[DataProvider('badInventories')]
    public function testInventoryRefusesWhatItCannotStore(array $input): void
    {
        [$status, $body] = $this->call('saveInventory', $input + ['items' => []]);

        self::assertSame(422, $status, json_encode($body, JSON_UNESCAPED_UNICODE));
        $q = $this->db->pdo()->prepare('SELECT COUNT(*) FROM accounting_balance_inventory WHERE supplier_id = ?');
        $q->execute([$this->supplier]);
        self::assertSame(0, (int) $q->fetchColumn());
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function badInventories(): iterable
    {
        yield 'neznámé vyřešení' => [['items' => [['account_id' => 1, 'resolution' => 'done']]]];
        yield 'položka bez účtu' => [['items' => [['counted_balance' => 100, 'resolution' => 'resolved']]]];
        yield 'účet textem' => [['items' => [['account_id' => '221.x']]]];
        yield 'účet dvakrát' => [['items' => [['account_id' => 1], ['account_id' => '1']]]];
        yield 'položka není objekt' => [['items' => ['221']]];
        yield 'neexistující datum' => [['inventory_date' => '2096-02-31']];
        yield 'dokončení textem' => [['complete' => 'možná']];
    }

    /** Text „false" nesmí inventarizaci dokončit ani potvrdit posouzení pohledávky (§ 59 odst. 4 vyhlášky 500). */
    public function testTextFalseIsNotConfirmation(): void
    {
        [, $preview] = $this->call('inventory');
        $items = array_map(static fn (array $row): array => ['account_id' => $row['account_id'], 'counted_balance' => $row['ks_md'] - $row['ks_d'], 'resolution' => 'resolved'], $preview['rows']);
        [$status, $saved] = $this->call('saveInventory', ['items' => $items, 'complete' => 'false']);
        self::assertSame(200, $status, json_encode($saved, JSON_UNESCAPED_UNICODE));
        self::assertFalse($saved['completed']);

        [$status, $body] = $this->call('runStep', ['amount' => -21000, 'prudence_confirmed' => 'false'], args: ['step' => 'deferred_tax']);
        self::assertSame(422, $status);
        self::assertSame('prudence_check_required', $body['error']['code']);
    }
}
