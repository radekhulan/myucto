<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Accounting\Bank\BankPostingSuggestionAction;
use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Action\Bank\BankTransactionListAction;
use MyInvoice\Action\Bank\BankTransactionOriginalAmountAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * #136: přehled „Všechny pohyby" (GET /api/bank-transactions) je bankovní přehled,
 * ne účetní funkce. Firma v daňové evidenci ho čte (dřív 403 z účetního endpointu),
 * dostane jen vlastní pohyby a žádný stav zaúčtování. Podvojné účetnictví dostane
 * totéž co z účetního endpointu, který zůstává jen pro double_entry.
 *
 * DB běží v transakci (rollback v tearDown).
 */
#[Group('integration')]
final class BankTransactionListTest extends TestCase
{
    private const YEAR = 2096;
    private const ACCOUNT = '9990136185';
    private const MARK = '__TEST-ISSUE136';

    private Connection $db;
    private BankTransactionListAction $list;
    private BankStatementAction $statements;
    private int $statementId = 0;
    private BankTransactionOriginalAmountAction $original;
    private BankPostingSuggestionAction $accounting;
    private JournalEntryRepository $journal;
    private AccountingPeriodRepository $periods;
    private ChartOfAccountsSeeder $seeder;

    private int $supplierId = 0;
    private int $userId = 0;
    /** @var array<string,int> */
    private array $tx = [];
    private int $foreignTx = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->db->pdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        // Akce mimo try: chybějící endpoint musí test shodit, ne tiše přeskočit.
        $this->list       = $container->get(BankTransactionListAction::class);
        $this->statements = $container->get(BankStatementAction::class);
        $this->original   = $container->get(BankTransactionOriginalAmountAction::class);
        $this->accounting = $container->get(BankPostingSuggestionAction::class);
        $this->journal    = $container->get(JournalEntryRepository::class);
        $this->periods    = $container->get(AccountingPeriodRepository::class);
        $this->seeder     = $container->get(ChartOfAccountsSeeder::class);

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier/uživatel v DB.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        $statementId = $this->statementId = $this->addStatement($this->supplierId, self::ACCOUNT);
        $this->tx['income'] = $this->addTx($statementId, self::YEAR . '-04-01', 1200.0, 'Odběratel');
        $this->tx['expense'] = $this->addTx($statementId, self::YEAR . '-05-02', -300.0, 'Dodavatel');
        $this->db->pdo()->prepare("UPDATE bank_transactions SET match_status = 'ignored' WHERE id = ?")
            ->execute([$this->tx['expense']]);

        // Cizí firma se STEJNÝM číslem účtu a stejnou značkou v popisu — do přehledu nesmí prosáknout.
        $foreign = $this->cloneSupplier();
        $this->foreignTx = $this->addTx($this->addStatement($foreign, self::ACCOUNT), self::YEAR . '-04-03', 999.0, 'Cizí');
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

    public function testTaxEvidenceCompanyReadsAllOwnMovementsWithoutAccountingData(): void
    {
        $this->setMode('tax_evidence');

        $res = $this->movements(['q' => self::MARK]);
        self::assertSame(200, $res['status']);
        $ids = array_column($res['body']['items'], 'id');
        sort($ids);
        $expected = [$this->tx['income'], $this->tx['expense']];
        sort($expected);
        // Celý přehled: i ignorovaný pohyb, ale nic z cizí firmy.
        self::assertSame($expected, $ids);
        self::assertNotContains($this->foreignTx, $ids);
        self::assertSame(2, $res['body']['total']);
        self::assertSame('all', $res['body']['scope']);
        self::assertContains(self::YEAR, $res['body']['years']);
        foreach ($res['body']['items'] as $item) {
            self::assertNull($item['posting'], 'Mimo podvojné účetnictví žádný stav zaúčtování.');
            self::assertFalse($item['period_closed'], 'Daňová evidence nemá účetní období.');
        }

        // Filtry přehledu fungují i tady; zaúčtování se ignoruje.
        $byStatus = $this->movements(['q' => self::MARK, 'status' => 'ignored']);
        self::assertSame([$this->tx['expense']], array_column($byStatus['body']['items'], 'id'));
        $byYear = $this->movements(['q' => self::MARK, 'year' => (string) (self::YEAR - 1)]);
        self::assertSame(0, $byYear['body']['total']);
        $byAccount = $this->movements(['q' => self::MARK, 'account' => '000000' . self::ACCOUNT]);
        self::assertSame(2, $byAccount['body']['total']);
        $posting = $this->movements(['q' => self::MARK, 'posting_status' => 'posted']);
        self::assertSame(2, $posting['body']['total'], 'Filtr zaúčtování v daňové evidenci nic neodfiltruje.');
        $sorted = $this->movements(['q' => self::MARK, 'sort' => 'amount', 'direction' => 'asc']);
        self::assertSame([$this->tx['expense'], $this->tx['income']], array_column($sorted['body']['items'], 'id'));

        // Účetní fronta zůstává jen pro podvojné účetnictví.
        $queue = $this->decode($this->accounting->unposted($this->request(['scope' => 'unposted']), new Psr7Response()));
        self::assertSame(403, $queue['status']);
        $count = $this->decode($this->accounting->unpostedCount($this->request([]), new Psr7Response()));
        self::assertSame(403, $count['status']);
    }

    public function testDoubleEntryGetsPostingStateAndSameResultAsAccountingEndpoint(): void
    {
        $this->setMode('double_entry');
        $this->seeder->seedForSupplier($this->supplierId);
        $periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $accountId = (int) $this->db->pdo()->query(
            "SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '221' LIMIT 1"
        )->fetchColumn();
        if ($accountId === 0) {
            $this->markTestSkipped('Osnova nemá účet 221.');
        }
        $entryId = $this->journal->insert(
            [
                'supplier_id' => $this->supplierId, 'period_id' => $periodId, 'entry_date' => self::YEAR . '-04-01',
                'source_type' => 'bank', 'source_id' => $this->tx['income'],
                'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
            ],
            [
                ['account_id' => $accountId, 'side' => 'debit', 'amount' => 1200.0],
                ['account_id' => $accountId, 'side' => 'credit', 'amount' => 1200.0],
            ],
        );

        $res = $this->movements(['q' => self::MARK]);
        self::assertSame(200, $res['status']);
        $byId = array_column($res['body']['items'], null, 'id');
        self::assertNotContains($this->foreignTx, array_keys($byId));
        self::assertSame('posted', $byId[$this->tx['income']]['posting']['status']);
        self::assertSame($entryId, $byId[$this->tx['income']]['posting']['journal_entry_id']);
        self::assertSame(403, $this->writeOriginalAmount($this->tx['income'], ['currency' => 'EUR', 'amount' => 12])['status']);
        self::assertNull($this->detail($this->tx['income'])['body']['original_amount']);

        $posted = $this->movements(['q' => self::MARK, 'posting_status' => 'posted']);
        self::assertSame([$this->tx['income']], array_column($posted['body']['items'], 'id'));

        // Účetní endpoint se scope=all vrací totéž, fronta jen nezaúčtované a neignorované.
        $legacy = $this->decode($this->accounting->unposted($this->request(['q' => self::MARK, 'scope' => 'all']), new Psr7Response()));
        self::assertSame(200, $legacy['status']);
        self::assertSame($res['body'], $legacy['body']);
        $queue = $this->decode($this->accounting->unposted($this->request(['q' => self::MARK]), new Psr7Response()));
        self::assertSame([], array_column($queue['body']['items'], 'id'));
    }

    public function testFilteredBankInsightsAreScopedToAllMatchingRowsAndSelection(): void
    {
        $this->setMode('tax_evidence');
        $res = $this->movements([
            'advanced_filter' => json_encode(['join' => 'or', 'rules' => [
                ['field' => 'amount', 'op' => 'gt', 'value' => '950'],
                ['field' => 'amount', 'op' => 'lt', 'value' => '0'],
            ]], JSON_THROW_ON_ERROR),
            'per_page' => '1',
            'q' => self::MARK,
            'summary_field' => 'amount',
            'summary_selection' => $this->tx['income'] . ',' . $this->foreignTx,
            'filter_options' => 'partner',
        ]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        self::assertSame(2, $res['body']['total']);
        self::assertCount(1, $res['body']['items']);
        $insights = $res['body']['insights'];
        self::assertSame(['Dodavatel', 'Odběratel'], $insights['options']);
        self::assertSame([2], array_column($insights['filtered'], 'count'));
        self::assertSame(['900.00'], array_column($insights['filtered'], 'sum'));
        self::assertSame(['1200.00'], array_column($insights['selected'], 'sum'));
    }

    public function testStatementDetailFiltersMovementsLikeTheMovementList(): void
    {
        $this->setMode('tax_evidence');
        $other = $this->addTx($this->addStatement($this->supplierId, self::ACCOUNT), self::YEAR . '-06-01', 1200.0, 'Odběratel');

        foreach ([['q' => 'Odběratel'], ['q' => '1 200,00'], ['advanced_filter' => $this->amountOver('950')]] as $query) {
            $res = $this->statementDetail($query);
            self::assertSame(200, $res['status'], json_encode($res['body']));
            self::assertSame([$this->tx['income']], array_column($res['body']['transactions'], 'id'));
            self::assertSame(1, $res['body']['transactions_meta']['total']);

            // Hromadná akce „všech N podle filtru" z detailu musí vybrat tytéž pohyby, ne celou firmu.
            $list = $this->movements($query + ['statement_id' => (string) $this->statementId]);
            self::assertSame([$this->tx['income']], array_column($list['body']['items'], 'id'));
            self::assertNotContains($other, array_column($list['body']['items'], 'id'));
        }

        self::assertSame(2, $this->statementDetail([])['body']['transactions_meta']['total']);
        self::assertSame(0, $this->statementDetail(['q' => '100%'])['body']['transactions_meta']['total']);
        self::assertSame(422, $this->statementDetail(['advanced_filter' => '{"join":"or","rules":[{"field":"nic","op":"eq","value":"1"}]}'])['status']);
    }

    public function testStatementDetailInsightsCoverOnlyTheStatement(): void
    {
        $this->setMode('tax_evidence');
        $other = $this->addTx($this->addStatement($this->supplierId, self::ACCOUNT), self::YEAR . '-06-01', 7000.0, 'Jiný výpis');
        $res = $this->statementDetail([
            'per_page' => '1', 'summary_field' => 'amount', 'filter_options' => 'partner',
            'summary_selection' => $this->tx['income'] . ',' . $other . ',' . $this->foreignTx,
        ]);
        self::assertSame(200, $res['status'], json_encode($res['body']));
        $insights = $res['body']['insights'];
        self::assertSame(['Dodavatel', 'Odběratel'], $insights['options']);
        self::assertSame(['900.00'], array_column($insights['filtered'], 'sum'));
        self::assertSame(['1200.00'], array_column($insights['selected'], 'sum'));
        self::assertArrayNotHasKey('insights', $this->statementDetail([])['body']);
    }

    private function amountOver(string $amount): string
    {
        return json_encode(['join' => 'or', 'rules' => [['field' => 'amount', 'op' => 'gt', 'value' => $amount]]], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string,string> $query
     * @return array{status:int, body:array<string,mixed>}
     */
    private function statementDetail(array $query): array
    {
        return $this->decode($this->statements->detail($this->request($query), new Psr7Response(), ['id' => (string) $this->statementId]));
    }

    public function testDetailReturnsOneOwnMovementAndHidesForeign(): void
    {
        $this->setMode('tax_evidence');
        $own = $this->detail($this->tx['income']);
        self::assertSame(200, $own['status'], json_encode($own['body']));
        self::assertSame($this->tx['income'], $own['body']['id']);
        self::assertArrayHasKey('amount_czk', $own['body']);
        self::assertArrayHasKey('original_amount', $own['body']);
        self::assertNull($own['body']['original_currency']);

        self::assertSame(404, $this->detail($this->foreignTx)['status'], 'pohyb cizí firmy se nesmí vrátit');
        self::assertSame(404, $this->detail(0)['status']);
    }

    public function testOriginalAmountIsReadableButRestrictedTokenCannotReprocessMatchedPayment(): void
    {
        $this->setMode('double_entry');
        $tx = $this->tx['expense'];
        $input = ['currency' => 'EUR', 'amount' => '12.30'];
        self::assertSame(404, $this->writeOriginalAmount($this->foreignTx, $input)['status']);
        $saved = $this->writeOriginalAmount($tx, $input);
        self::assertSame(200, $saved['status'], json_encode($saved['body']));
        self::assertSame(-12.3, $this->detail($tx)['body']['original_amount']);
        self::assertSame('EUR', $this->detail($tx)['body']['original_currency']);
        self::assertSame(422, $this->writeOriginalAmount($tx, ['original_amount' => 14])['status']);
        $this->addPaymentMatch($this->supplierId, $tx, $this->addPurchase($this->supplierId, 'FP-ORIG'));
        self::assertSame(403, $this->writeOriginalAmount($tx, [])['status']);
        self::assertSame(-12.3, $this->detail($tx)['body']['original_amount']);
        self::assertSame(200, $this->writeOriginalAmount($tx, [], true)['status']);
        self::assertNull($this->detail($tx)['body']['original_amount']);
    }

    private function writeOriginalAmount(int $id, array $body, bool $full = false): array
    {
        $request = \MyInvoice\Security\RequestAuthorization::asBearer($this->request([])->withMethod('PUT'))
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write', 'system_write' => $full])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(0, 'Synthetic staff', 'staff', true, ['bank' => 2, 'bank.match' => 2]))
            ->withParsedBody($body);
        return $this->decode(($this->original)($request, new Psr7Response(), ['id' => $id]));
    }

    public function testPurchaseMatchIsOldestOwnMatchAndForeignMatchDoesNotLeak(): void
    {
        $this->setMode('tax_evidence');
        $foreign = $this->cloneSupplier();
        $old = $this->addPurchase($this->supplierId, 'FP-136-OLD');
        $new = $this->addPurchase($this->supplierId, 'FP-136-NEW');
        $alien = $this->addPurchase($foreign, 'FP-136-CIZI');

        // Příjem: dvě vlastní párování, přehled ukazuje nejstarší z nich.
        $this->addPaymentMatch($this->supplierId, $this->tx['income'], $old);
        $this->addPaymentMatch($this->supplierId, $this->tx['income'], $new);
        // Výdej: nejstarší párování patří cizí firmě, její doklad se nesmí ukázat.
        $this->addPaymentMatch($foreign, $this->tx['expense'], $alien);
        $this->addPaymentMatch($this->supplierId, $this->tx['expense'], $new);

        $byId = array_column($this->movements(['q' => self::MARK])['body']['items'], null, 'id');
        self::assertSame($old, $byId[$this->tx['income']]['matched_purchase_invoice_id']);
        self::assertSame('FP-136-OLD', $byId[$this->tx['income']]['matched_purchase_ref']);
        self::assertNotSame($alien, $byId[$this->tx['expense']]['matched_purchase_invoice_id']);
        self::assertNotSame('FP-136-CIZI', $byId[$this->tx['expense']]['matched_purchase_ref']);

        // Řazení podle dokladu stránkuje celý rozsah: pohyb bez vlastního dokladu je poslední.
        foreach (['asc', 'desc'] as $direction) {
            $pages = [];
            foreach ([1, 2] as $page) {
                $res = $this->movements([
                    'q' => self::MARK, 'sort' => 'invoice', 'direction' => $direction,
                    'per_page' => '1', 'page' => (string) $page,
                ]);
                self::assertSame(2, $res['body']['total']);
                $pages[] = array_column($res['body']['items'], 'id');
            }
            self::assertSame([[$this->tx['income']], [$this->tx['expense']]], $pages, $direction);
        }
    }

    public function testAutoPostedActivityLogMarksOnlyOwnEntries(): void
    {
        $this->setMode('double_entry');
        $this->seeder->seedForSupplier($this->supplierId);
        $periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');
        $accountId = (int) $this->db->pdo()->query(
            "SELECT id FROM chart_of_accounts WHERE supplier_id = {$this->supplierId} AND account_code = '221' LIMIT 1"
        )->fetchColumn();
        if ($accountId === 0) {
            $this->markTestSkipped('Osnova nemá účet 221.');
        }
        $entries = [];
        foreach (['income' => 1200.0, 'expense' => 300.0] as $key => $amount) {
            $entries[$key] = $this->journal->insert(
                [
                    'supplier_id' => $this->supplierId, 'period_id' => $periodId, 'entry_date' => self::YEAR . '-05-02',
                    'source_type' => 'bank', 'source_id' => $this->tx[$key],
                    'posted_at' => date('Y-m-d H:i:s'), 'posted_by' => $this->userId,
                ],
                [
                    ['account_id' => $accountId, 'side' => 'debit', 'amount' => $amount],
                    ['account_id' => $accountId, 'side' => 'credit', 'amount' => $amount],
                ],
            );
        }
        $foreign = $this->cloneSupplier();
        $log = $this->db->pdo()->prepare(
            "INSERT INTO activity_log (supplier_id, user_id, action, payload) VALUES (?, NULL, 'bank_match.auto_posted', ?)"
        );
        $log->execute([$this->supplierId, json_encode(['journal_entry_id' => $entries['income']])]);
        // Záznam cizí firmy se stejným id zápisu nesmí výdej označit za automatický.
        $log->execute([$foreign, json_encode(['journal_entry_id' => $entries['expense']])]);

        $byId = array_column($this->movements(['q' => self::MARK])['body']['items'], null, 'id');
        $income = $byId[$this->tx['income']]['posting'];
        self::assertSame($entries['income'], $income['journal_entry_id']);
        self::assertTrue($income['automated']);
        self::assertSame('payment_match', $income['automation_source']);
        $expense = $byId[$this->tx['expense']]['posting'];
        self::assertSame($entries['expense'], $expense['journal_entry_id']);
        self::assertFalse($expense['automated']);
        self::assertNull($expense['automation_source']);
    }

    private function addPurchase(int $supplierId, string $number): int
    {
        $pdo = $this->db->pdo();
        $currencyId = (int) ($pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $countryId = (int) ($pdo->query('SELECT id FROM countries ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $pdo->prepare(
            "INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id,
                                  main_email, currency_default_id, is_customer, is_vendor)
             VALUES (?, ?, 'Test 1', 'Praha', '11000', ?, 'vendor136@example.test', ?, 0, 1)"
        )->execute([$supplierId, self::MARK . ' ' . $number, $countryId, $currencyId]);
        $vendorId = (int) $pdo->lastInsertId();
        $d = self::YEAR . '-04-01';
        $pdo->prepare(
            "INSERT INTO purchase_invoices
                (supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind,
                 issue_date, tax_date, due_date, received_at, currency_id, vendor_snapshot,
                 total_without_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, ?, 'invoice', ?, ?, ?, ?, ?, '{}', 100, 100, 'received', ?)"
        )->execute([$supplierId, $vendorId, (string) random_int(10000000, 99999999), $number, $d, $d, $d, $d, $currencyId, $this->userId]);
        return (int) $pdo->lastInsertId();
    }

    private function addPaymentMatch(int $supplierId, int $txId, int $purchaseId): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO payment_matches (supplier_id, bank_transaction_id, purchase_invoice_id, amount, match_type)
             VALUES (?, ?, ?, 100, 'manual')"
        )->execute([$supplierId, $txId, $purchaseId]);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function detail(int $id): array
    {
        return $this->decode($this->list->detail($this->request([]), new Psr7Response(), ['id' => (string) $id]));
    }

    public function testMissingSupplierIsRejected(): void
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/bank-transactions')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
        self::assertSame(400, $this->decode(($this->list)($req, new Psr7Response()))['status']);
    }

    private function setMode(string $mode): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET accounting_mode = ? WHERE id = ?')->execute([$mode, $this->supplierId]);
    }

    private function addStatement(int $supplierId, string $account): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO bank_statements
                (supplier_id, source, file_name, file_hash, account_number, bank_code, currency,
                 statement_number, statement_date, prev_balance, curr_balance, transaction_count, imported_by)
             VALUES (?, 'gpc', ?, ?, ?, '0100', 'CZK', '1', ?, 0, 0, 2, NULL)"
        )->execute([
            $supplierId,
            self::MARK . '.gpc',
            hash('sha256', self::MARK . $supplierId . uniqid('', true)),
            $account,
            self::YEAR . '-05-31',
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function addTx(int $statementId, string $date, float $amount, string $counterparty): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, counterparty_account, counterparty_name,
                 description, import_fingerprint)
             VALUES (?, ?, ?, 'CZK', '1000000005', ?, ?, ?)"
        )->execute([
            $statementId, $date, $amount, $counterparty, self::MARK . ' ' . $counterparty,
            hash('sha256', self::MARK . $counterparty . uniqid('', true)),
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function cloneSupplier(): int
    {
        $this->db->pdo()->prepare(
            "INSERT INTO supplier
                (company_name,display_name,street,city,zip,country_id,is_vat_payer,email,
                 default_currency_id,default_vat_rate_id,default_payment_due_days,default_hourly_rate,accounting_mode)
             SELECT '__TEST ISSUE136 B','__TEST ISSUE136 B',street,city,zip,country_id,0,
                    CONCAT('issue136-', id, '-', UNIX_TIMESTAMP(), '@example.test'),
                    default_currency_id,default_vat_rate_id,default_payment_due_days,default_hourly_rate,'tax_evidence'
               FROM supplier WHERE id=?"
        )->execute([$this->supplierId]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * @param array<string,string> $query
     * @return array{status:int, body:array<string,mixed>}
     */
    private function movements(array $query): array
    {
        return $this->decode(($this->list)($this->request($query), new Psr7Response()));
    }

    /** @param array<string,string> $query */
    private function request(array $query): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/bank-transactions')
            ->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'accountant']);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function decode(ResponseInterface $resp): array
    {
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
