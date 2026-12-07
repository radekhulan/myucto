<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\AccountingPeriodAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\AccountingPeriodDeletion;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Closing\ClosingException;
use MyInvoice\Service\Accounting\Closing\ClosingService;
use MyInvoice\Service\Accounting\PostingService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Smazání omylem vzniklého účetního období (rok založený zaúčtováním dokladu se starým
 * datem) a nález v předběžných kontrolách, který k nápravě vede.
 *
 * Izolovaný supplier, transakce s rollbackem v tearDown, soft-skip bez cfg.php.
 */
#[Group('integration')]
final class AccountingPeriodDeletionTest extends TestCase
{
    private const START = 2098;
    private const STRAY = 2088;

    private Connection $db;
    private AccountingPeriodAction $action;
    private AccountingPeriodRepository $periods;
    private PostingService $posting;
    private ClosingService $closing;

    private int $supplierId = 0;
    private int $userId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db      = $container->get(Connection::class);
            $this->action  = $container->get(AccountingPeriodAction::class);
            $this->periods = $container->get(AccountingPeriodRepository::class);
            $this->posting = $container->get(PostingService::class);
            $this->closing = $container->get(ClosingService::class);
            $seeder        = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId   = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId    = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId         = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($this->userId === 0 || $currencyId === 0 || $vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (user/currency/vat_rate/country) v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $stmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode, accounting_starts_on)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "period-delete@example.com", ?, ?, "double_entry", ?)'
        );
        $stmt->execute(['Zbloudilé období s.r.o.', $czId, $currencyId, $vatRateId, self::START . '-01-01']);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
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

    /**
     * Nová tabulka s odkazem na období musí do seznamu, jinak by smazání buď spadlo
     * na cizím klíči, nebo (u ON DELETE CASCADE) tiše odneslo její řádky.
     */
    public function testDependentColumnsCoverEveryForeignKeyToPeriods(): void
    {
        $stmt = $this->db->pdo()->query(
            "SELECT k.TABLE_NAME, k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = 'accounting_periods'
                AND k.REFERENCED_COLUMN_NAME = 'id'"
        );
        $missing = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$table, $column]) {
            if (!in_array($column, AccountingPeriodDeletion::DEPENDENT_COLUMNS[$table] ?? [], true)) {
                $missing[] = $table . '.' . $column;
            }
        }
        self::assertSame([], array_values(array_unique($missing)));
        self::assertNotEmpty(AccountingPeriodDeletion::DEPENDENT_COLUMNS);
    }

    public function testDeletesEmptyStrayPeriodBeforeAccountingStartAndAudits(): void
    {
        $real = $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');

        $list = $this->list();
        self::assertTrue($list[$stray]['deletable']);
        self::assertFalse($list[$real]['deletable']);

        $res = $this->delete($stray);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        self::assertNull($this->periods->findById($this->supplierId, $stray));
        self::assertNotNull($this->periods->findById($this->supplierId, $real));
        $log = $this->db->pdo()->prepare(
            "SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'accounting.period_deleted' AND entity_id = ?"
        );
        $log->execute([$this->supplierId, $stray]);
        $payload = json_decode((string) $log->fetchColumn(), true);
        self::assertSame(self::STRAY, $payload['fiscal_year'] ?? null);
        self::assertSame('posting', $payload['created_reason'] ?? null);
    }

    public function testPeriodWithJournalEntryIsRefused(): void
    {
        $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');
        $this->manual(self::STRAY . '-10-21');

        self::assertFalse($this->list()[$stray]['deletable']);
        $res = $this->delete($stray);

        self::assertSame(409, $res['status']);
        self::assertSame('period_has_entries', $res['body']['error']['code']);
        self::assertSame(1, $res['body']['error']['entries_count']);
        self::assertNotNull($this->periods->findById($this->supplierId, $stray));
    }

    /** I koncept zápisu drží období (smazání by ho odneslo nebo spadlo na cizím klíči). */
    public function testDraftEntryAlsoBlocksDeletion(): void
    {
        $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');
        $this->db->pdo()->prepare(
            "INSERT INTO journal_entries (supplier_id, period_id, entry_date, description, source_type, posted_at)
             VALUES (?, ?, ?, 'koncept', 'manual', NULL)"
        )->execute([$this->supplierId, $stray, self::STRAY . '-05-01']);

        $res = $this->delete($stray);

        self::assertSame(409, $res['status']);
        self::assertSame('period_has_entries', $res['body']['error']['code']);
    }

    public function testPeriodInsideSeriesIsRefusedButLastPeriodIsAllowed(): void
    {
        $this->period(self::START, 'setup');
        $middle = $this->period(self::START + 1, null);
        $last = $this->period(self::START + 2, 'posting');

        $list = $this->list();
        self::assertFalse($list[$middle]['deletable']);
        self::assertTrue($list[$last]['deletable']);

        $res = $this->delete($middle);
        self::assertSame(422, $res['status']);
        self::assertSame('period_inside_series', $res['body']['error']['code']);
        self::assertNotNull($this->periods->findById($this->supplierId, $middle));

        self::assertSame(200, $this->delete($last)['status']);
        // Teď je prostřední rok posledním a smazat jde i on — mezera nevznikne.
        self::assertSame(200, $this->delete($middle)['status']);
    }

    public function testFirstRealPeriodIsRefused(): void
    {
        $real = $this->period(self::START, 'setup');

        $res = $this->delete($real);

        self::assertSame(422, $res['status']);
        self::assertSame('period_is_accounting_start', $res['body']['error']['code']);
    }

    public function testClosingClosedAndApprovedPeriodsAreRefused(): void
    {
        $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');
        foreach (['closing', 'closed', 'approved'] as $status) {
            $this->db->pdo()->prepare('UPDATE accounting_periods SET status = ?, approved_at = IF(? = "approved", NOW(), NULL) WHERE id = ?')
                ->execute([$status, $status, $stray]);

            self::assertFalse($this->list()[$stray]['deletable'], $status);
            $res = $this->delete($stray);
            self::assertSame(422, $res['status'], $status);
            self::assertSame('period_not_open', $res['body']['error']['code'], $status);
        }
        // Znovu otevřené období po schválení (approved_at zůstává navždy) smazat nejde.
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'open' WHERE id = ?")->execute([$stray]);
        self::assertSame('period_not_open', $this->delete($stray)['body']['error']['code']);
        self::assertNotNull($this->periods->findById($this->supplierId, $stray));
    }

    /** Kroky uzávěrky mají ON DELETE CASCADE — smazání je nesmí tiše odnést. */
    public function testDependentRowsBlockDeletionEvenWithCascade(): void
    {
        $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');
        $this->db->pdo()->prepare(
            "INSERT INTO accounting_closing_steps (supplier_id, period_id, step_key, status) VALUES (?, ?, 'precheck', 'done')"
        )->execute([$this->supplierId, $stray]);

        self::assertFalse($this->list()[$stray]['deletable']);
        $res = $this->delete($stray);

        self::assertSame(409, $res['status']);
        self::assertSame('period_has_dependent_rows', $res['body']['error']['code']);
        self::assertSame(['accounting_closing_steps'], $res['body']['error']['tables']);
        $steps = $this->db->pdo()->prepare('SELECT COUNT(*) FROM accounting_closing_steps WHERE period_id = ?');
        $steps->execute([$stray]);
        self::assertSame(1, (int) $steps->fetchColumn());
    }

    public function testStaleRowVersionAndApiTokenAreRefused(): void
    {
        $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');

        $res = $this->delete($stray, $this->rowVersion($stray) + 1);
        self::assertSame(409, $res['status']);
        self::assertSame('version_conflict', $res['body']['error']['code']);

        $res = $this->delete($stray, null, bearer: true);
        self::assertSame(403, $res['status']);
        self::assertSame('period_delete_token_forbidden', $res['body']['error']['code']);
        self::assertNotNull($this->periods->findById($this->supplierId, $stray));
    }

    /**
     * Uzávěrka prvního skutečného roku: nález `prior_period_open` musí říct, že předchozí
     * rok leží před začátkem účetnictví, vyjmenovat jeho zápisy a po jejich zrušení
     * a smazání období zmizet. Zahájení uzávěrky vrací vlastní kód s postupem.
     */
    public function testPrecheckExplainsStrayPriorPeriodAndClearsAfterDeletion(): void
    {
        $real = $this->period(self::START, 'setup');
        $stray = $this->period(self::STRAY, 'posting');
        $entryId = $this->manual(self::STRAY . '-10-21', 'PF-STRAY-1');

        $prior = $this->priorCheck($real);
        self::assertFalse($prior['ok']);
        $meta = $prior['value']['before_accounting_start'] ?? null;
        self::assertIsArray($meta);
        self::assertSame($stray, $meta['period_id']);
        self::assertSame(self::START . '-01-01', $meta['accounting_starts_on']);
        self::assertSame(1, $meta['entry_count']);
        self::assertFalse($meta['deletable']);
        self::assertSame($entryId, $prior['value']['items'][0]['entry_id']);
        self::assertSame('PF-STRAY-1', $prior['value']['items'][0]['doc_no']);
        self::assertSame(self::STRAY . '-10-21', $prior['value']['items'][0]['entry_date']);

        try {
            $this->closing->start($this->supplierId, $real, $this->rowVersion($real));
            self::fail('Očekávána ClosingException previous_period_before_accounting_start.');
        } catch (ClosingException $e) {
            self::assertSame('previous_period_before_accounting_start', $e->errorCode);
            self::assertStringContainsString((string) self::STRAY, $e->getMessage());
        }

        $this->db->pdo()->prepare('DELETE FROM journal_entries WHERE id = ? AND supplier_id = ?')->execute([$entryId, $this->supplierId]);
        self::assertTrue($this->priorCheck($real)['value']['before_accounting_start']['deletable']);
        self::assertSame(200, $this->delete($stray)['status']);

        $prior = $this->priorCheck($real);
        self::assertTrue($prior['ok']);
        self::assertNull($prior['value']);
    }

    /** Běžný otevřený loňský rok (v knihách) zůstává obyčejným nálezem bez návodu na smazání. */
    public function testOrdinaryOpenPriorYearIsNotReportedAsStray(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_starts_on = ? WHERE id = ?')
            ->execute([(self::START - 1) . '-01-01', $this->supplierId]);
        $this->period(self::START - 1, 'setup');
        $real = $this->period(self::START, null);

        $prior = $this->priorCheck($real);

        self::assertFalse($prior['ok']);
        self::assertSame(['fiscal_year' => self::START - 1, 'status' => 'open'], $prior['value']);
    }

    private function period(int $year, ?string $reason): int
    {
        return $this->periods->create($this->supplierId, $year, $year . '-01-01', $year . '-12-31', $reason);
    }

    private function manual(string $date, ?string $documentNo = null): int
    {
        return $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '518', 'side' => 'debit', 'amount' => 1000.00],
            ['account_code' => '321', 'side' => 'credit', 'amount' => 1000.00],
        ], array_filter(['entry_date' => $date, 'posted_by' => $this->userId, 'document_no' => $documentNo]));
    }

    private function rowVersion(int $id): int
    {
        return (int) $this->periods->findById($this->supplierId, $id)['row_version'];
    }

    /** @return array<string,mixed> */
    private function priorCheck(int $periodId): array
    {
        $method = new \ReflectionMethod(ClosingService::class, 'buildErrorChecks');
        $checks = $method->invoke($this->closing, $this->supplierId, $this->periods->findById($this->supplierId, $periodId));
        foreach ($checks as $check) {
            if ($check['key'] === 'prior_period_open') {
                return $check;
            }
        }
        self::fail('Kontrola prior_period_open chybí.');
    }

    /** @return array<int,array<string,mixed>> */
    private function list(): array
    {
        $req = $this->request('GET', '/api/accounting/periods');
        $resp = $this->action->list($req, new Psr7Response());
        $resp->getBody()->rewind();
        $rows = json_decode((string) $resp->getBody(), true);
        $rows = $rows['data'] ?? $rows;
        return array_column($rows, null, 'id');
    }

    /**
     * @return array{status:int, body:array<string,mixed>}
     */
    private function delete(int $id, ?int $rowVersion = null, bool $bearer = false): array
    {
        $req = $this->request('DELETE', '/api/accounting/periods/' . $id)
            ->withQueryParams(['row_version' => (string) ($rowVersion ?? $this->rowVersion($id))]);
        if ($bearer) {
            $req = $req->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        }
        $resp = $this->action->delete($req, new Psr7Response(), ['id' => (string) $id]);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    private function request(string $method, string $uri): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $uri)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }
}
