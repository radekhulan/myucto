<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\JournalAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Náhled kontace před zaúčtováním dokladu.
 *
 * Do jeho zavedení se doklad zaúčtoval rovnou po `confirm()` a uživatel návrh nikdy
 * neviděl. U dokladu v cizí měně nebo v přenesené daňové povinnosti má zápis víc než
 * dva řádky, takže slepé odklepnutí je přesně ten úkon, po kterém se chyba hledá
 * zpětně v deníku.
 *
 * Testy hlídají to podstatné: že náhled NIC NEZAPÍŠE a že vrací TYTÉŽ řádky, které
 * zaúčtování opravdu vyrobí. Náhled, který se s výsledkem rozejde, je horší než žádný —
 * uživatel by potvrzoval něco jiného, než co vznikne.
 */
#[Group('integration')]
final class PostingPreviewTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private JournalAction $action;
    private \MyInvoice\Service\Accounting\PostingService $posting;
    private \MyInvoice\Service\Accounting\Expense\ExpenseAutoClassifier $autoClassifier;

    private int $supplierId = 0;
    private int $vendorId = 0;
    private int $userId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db      = $c->get(Connection::class);
            $this->action  = $c->get(JournalAction::class);
            $this->posting = $c->get(\MyInvoice\Service\Accounting\PostingService::class);
            $this->autoClassifier = $c->get(\MyInvoice\Service\Accounting\Expense\ExpenseAutoClassifier::class);
            $seeder        = $c->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if (in_array(0, [$source, $this->userId, $this->currencyId, $czId, $this->vatRateId], true)) {
            $this->markTestSkipped('Chybí základní data.');
        }

        $pdo->beginTransaction();
        $this->inTx = true;
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $seeder->seedForSupplier($this->supplierId);

        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
                                  language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "Dodavatel", "Test 1", "Praha", "11000", ?, "v@example.com", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->vendorId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    /** Náhled vrátí vyrovnané řádky s názvy účtů — uživatel nepotvrzuje holá čísla. */
    public function testPreviewReturnsBalancedLinesWithAccountNames(): void
    {
        $id = $this->purchase(12_100.0);

        $data = $this->preview($id);

        self::assertTrue($data['balanced'], 'Návrh musí být vyrovnaný.');
        self::assertNotSame([], $data['lines']);
        self::assertNull($data['already_posted']);
        foreach ($data['lines'] as $line) {
            self::assertArrayHasKey('account_name', $line, 'Řádek nese název účtu.');
            self::assertContains($line['side'], ['debit', 'credit']);
        }
    }

    /** JÁDRO: náhled NIC nezapíše. Kdyby zapisoval, nebyl by to náhled. */
    public function testPreviewDoesNotWriteAnything(): void
    {
        $id = $this->purchase(12_100.0);
        $before = $this->entryCount();

        $this->preview($id);

        self::assertSame($before, $this->entryCount(), 'Náhled nesmí založit zápis v deníku.');
        $booked = $this->db->pdo()->prepare('SELECT booked_at FROM purchase_invoices WHERE id = ?');
        $booked->execute([$id]);
        self::assertNull($booked->fetchColumn(), 'Náhled nesmí označit doklad za zaúčtovaný.');
    }

    /** Jisté nákladové pravidlo se musí promítnout do náhledu, aniž by změnilo položku. */
    public function testPreviewUsesCertainExpenseRuleWithoutPersistingSuggestion(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO chart_of_accounts
                (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
             SELECT ?, "548.100", "Pojistné", "expense", "debit", 0, id
               FROM chart_of_accounts
              WHERE supplier_id = ? AND account_code = "548"'
        )->execute([$this->supplierId, $this->supplierId]);
        $pdo->prepare(
            'INSERT INTO expense_classification_rules
                (supplier_id, name, description_contains, expense_kind, target_account_code, priority, created_by)
             VALUES (?, "Pojistné → 548.100", "pojist", "service", "548.100", 10, ?)'
        )->execute([$this->supplierId, $this->userId]);

        $id = $this->purchase(35_485.0, 'Roční pojistné odpovědnosti');
        $item = $pdo->prepare(
            'SELECT expense_kind, expense_account_code
               FROM purchase_invoice_items WHERE purchase_invoice_id = ?'
        );
        $item->execute([$id]);
        $before = $item->fetch(\PDO::FETCH_ASSOC);

        $lines = $this->preview($id)['lines'];

        self::assertContains('548.100', array_column($lines, 'account_code'));
        $item->execute([$id]);
        self::assertSame($before, $item->fetch(\PDO::FETCH_ASSOC), 'GET náhled nesmí návrh uložit do položky.');
    }

    /**
     * Ručně zvolený druh nákladu (bez účtu, bez provenience automatu) jistý návrh
     * nepřebije — ani při zaúčtování, ani zápisem automatu. Dřív se chránil jen účet.
     */
    public function testManualExpenseKindIsNotOverriddenByCertainRule(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO chart_of_accounts
                (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id)
             SELECT ?, "548.100", "Pojistné", "expense", "debit", 0, id
               FROM chart_of_accounts
              WHERE supplier_id = ? AND account_code = "548"'
        )->execute([$this->supplierId, $this->supplierId]);
        $pdo->prepare(
            'INSERT INTO expense_classification_rules
                (supplier_id, name, description_contains, expense_kind, target_account_code, priority, created_by)
             VALUES (?, "Pojistné → 548.100", "pojist", "service", "548.100", 10, ?)'
        )->execute([$this->supplierId, $this->userId]);

        $id = $this->purchase(35_485.0, 'Roční pojistné odpovědnosti');
        $pdo->prepare("UPDATE purchase_invoice_items SET expense_kind = 'material', expense_account_code = NULL,
                          expense_classification_source = NULL WHERE purchase_invoice_id = ?")->execute([$id]);

        $accounts = array_column($this->preview($id)['lines'], 'account_code');
        self::assertNotContains('548.100', $accounts, 'Ruční druh nákladu nesmí přebít jisté pravidlo.');

        $changes = $this->autoClassifier->applyToInvoice($this->supplierId, $id);
        self::assertSame([], $changes, 'Automat nesmí přepsat ruční druh nákladu.');
    }

    /** Nedaňový doklad zachová druh nákladu, ale použije jeho nedaňovou analytiku. */
    public function testNonDeductiblePurchaseUsesMatchingNonDeductibleAnalytic(): void
    {
        $id = $this->purchase(773.50, 'Informace o radarech a dopravních kamerách', false);
        $lines = $this->preview($id)['lines'];

        self::assertContains('518.990', array_column($lines, 'account_code'));
        self::assertNotContains('518', array_column($lines, 'account_code'));
    }

    /** Firma s vlastní nedaňovou analytikou místo šablonové 518.990 dostane tu svou. */
    public function testNonDeductiblePurchaseUsesFirmsOwnNonDeductibleAnalytic(): void
    {
        $chart = new \MyInvoice\Repository\ChartOfAccountsRepository($this->db);
        $template = $chart->findByCode($this->supplierId, '518.990');
        $chart->update($this->supplierId, (int) $template['id'], ['is_active' => false]);
        $parent = $chart->findByCode($this->supplierId, '518');
        $own = $chart->insert($this->supplierId, ['account_code' => '518.999', 'name' => 'Ostatní služby - nedaňové',
            'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => false, 'parent_id' => (int) $parent['id']]);
        self::assertSame('deductible', $chart->findById($this->supplierId, $own)['tax_deductibility']);
        $chart->setTaxDeductibility($this->supplierId, $own, 'non_deductible', '2000-01-01');

        $id = $this->purchase(773.50, 'Informace o radarech a dopravních kamerách', false);
        $accounts = array_column($this->preview($id)['lines'], 'account_code');
        self::assertContains('518.999', $accounts);
        self::assertNotContains('518.990', $accounts);
        self::assertNotContains('518', $accounts);
    }

    /** Konkrétní nedaňový druh má přednost před obecnou analytikou 518.990. */
    public function testSpecificNonDeductibleAccountIsPreserved(): void
    {
        $id = $this->purchase(1_210.0, 'Občerstvení pro obchodní jednání', false);
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_items SET expense_account_code = "513" WHERE purchase_invoice_id = ?'
        )->execute([$id]);

        $lines = $this->preview($id)['lines'];

        self::assertContains('513', array_column($lines, 'account_code'));
        self::assertNotContains('518.990', array_column($lines, 'account_code'));
    }

    /** Samotná existence .990 nesmí přesměrovat běžný daňově uznatelný doklad. */
    public function testDeductiblePurchaseDoesNotUseNonDeductibleAnalytic(): void
    {
        $id = $this->purchase(1_210.0);
        $lines = $this->preview($id)['lines'];

        self::assertNotContains('518.990', array_column($lines, 'account_code'));
    }

    /**
     * Náhled a skutečné zaúčtování musí dát TYTÉŽ řádky.
     *
     * Kdyby si náhled počítal vlastní návrh, uživatel by potvrzoval něco jiného, než
     * co vznikne — a rozdíl by se našel až zpětně v deníku.
     */
    public function testPreviewMatchesWhatPostingActuallyProduces(): void
    {
        $id = $this->purchase(12_100.0);

        $previewLines = array_map(
            static fn (array $l): string => $l['account_code'] . '|' . $l['side'] . '|' . number_format($l['amount'], 2, '.', ''),
            $this->preview($id)['lines'],
        );
        $realLines = array_map(
            static fn (array $l): string => $l['account_code'] . '|' . $l['side'] . '|' . number_format((float) $l['amount'], 2, '.', ''),
            $this->posting->buildFromPurchaseInvoice($this->supplierId, $id),
        );

        self::assertSame($realLines, $previewLines);
    }

    /**
     * Složená forma: syntetika s jedinou analytikou se při zápisu přesměruje na analytiku.
     * Náhled ukazoval syrový kód z pravidla („321"), deník pak dostal „321.001".
     */
    public function testCompositePreviewShowsSingleAnalyticAsPosted(): void
    {
        $id = $this->purchase(12_100.0);
        $raw = array_column($this->posting->buildFromPurchaseInvoice($this->supplierId, $id), 'account_code');
        $synthetic = null;
        foreach ($raw as $code) {
            if (preg_match('/^3\d\d$/', (string) $code) === 1 && !in_array($code, ['343', '345'], true)) {
                $synthetic = (string) $code;
                break;
            }
        }
        self::assertNotNull($synthetic, 'Návrh přijaté faktury má syntetický účet závazku.');
        $this->db->pdo()->prepare(
            "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, parent_id, tax_deductibility, is_active)
             SELECT supplier_id, ?, 'Synthetic only analytic', account_type, normal_side, id, 'deductible', 1
               FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?"
        )->execute([$synthetic . '.001', $this->supplierId, $synthetic]);
        $this->db->pdo()->prepare(
            "DELETE c FROM chart_of_accounts c JOIN chart_of_accounts p ON p.id = c.parent_id
              WHERE c.supplier_id = ? AND p.account_code = ? AND c.account_code <> ?"
        )->execute([$this->supplierId, $synthetic, $synthetic . '.001']);

        $data = $this->preview($id);
        self::assertSame('composite', $data['entry_form']);
        $codes = array_column($data['lines'], 'account_code');
        self::assertContains($synthetic . '.001', $codes, 'Náhled ukazuje analytiku, na kterou zápis opravdu půjde.');
        self::assertNotContains($synthetic, $codes);

        $res = $this->action->postPurchase($this->request("POST", "/api/accounting/journal/post-purchase/" . $id)->withParsedBody([]), new Psr7Response(), ["id" => (string) $id]);
        self::assertLessThan(300, $res->getStatusCode(), (string) $res->getBody());
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.account_code FROM journal_entry_lines l
               JOIN journal_entries e ON e.id = l.entry_id
               JOIN chart_of_accounts c ON c.id = l.account_id
              WHERE e.supplier_id = ? AND e.source_type = "purchase_invoice" AND e.source_id = ?'
        );
        $stmt->execute([$this->supplierId, $id]);
        $posted = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        sort($posted);
        sort($codes);
        self::assertSame($posted, $codes, 'Náhled a deník mají tytéž účty.');
    }

    /** Pojistka: zápis na syntetiku, pod kterou má osnova víc analytik, náhled ohlásí. */
    public function testPreviewWarnsAboutSyntheticWithAnalytics(): void
    {
        $id = $this->purchase(12_100.0);
        $clean = $this->preview($id);
        self::assertSame([], $clean['synthetic_with_analytics']);
        $expense = null;
        foreach ($clean['lines'] as $line) {
            if (preg_match('/^5\d\d$/', (string) $line['account_code']) === 1) {
                $expense = (string) $line['account_code'];
                break;
            }
        }
        self::assertNotNull($expense, 'Návrh přijaté faktury má nákladovou syntetiku.');
        foreach (['.801', '.802'] as $suffix) {
            $this->db->pdo()->prepare(
                "INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, parent_id, tax_deductibility, is_active)
                 SELECT supplier_id, ?, 'Synthetic analytic', account_type, normal_side, id, 'deductible', 1
                   FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?"
            )->execute([$expense . $suffix, $this->supplierId, $expense]);
        }

        $data = $this->preview($id);
        self::assertContains($expense, array_column($data['lines'], 'account_code'));
        self::assertSame([$expense], $data['synthetic_with_analytics']);
    }

    public function testEditedPairsKeepTheirCounteraccountsAndSeparateCostCenters(): void
    {
        $this->setSingleFrom('2026-03-01');
        $id = $this->purchase(2_000.0);
        $lines = [
            ['pair_no' => 1, 'account_code' => '518', 'side' => 'debit', 'amount' => 1000, 'cost_center' => 'Služby', 'line_text' => 'První dvojice'],
            ['pair_no' => 2, 'account_code' => '501', 'side' => 'debit', 'amount' => 1000, 'cost_center' => 'Spotřeba', 'line_text' => 'Druhá dvojice'],
            ['pair_no' => 2, 'account_code' => '325', 'side' => 'credit', 'amount' => 1000, 'cost_center' => 'Jiný závazek'],
            ['pair_no' => 1, 'account_code' => '321', 'side' => 'credit', 'amount' => 1000, 'cost_center' => 'Dodavatelé', 'line_text' => 'První dvojice'],
        ];
        $lines[0] += ['currency_code' => 'EUR', 'fx_rate' => 25, 'amount_foreign' => 40, 'project_id' => PHP_INT_MAX];
        $response = $this->postEdited($id, $lines);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $entry = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($entry['lines'][0]['currency_code']);
        self::assertNull($entry['lines'][0]['project_id']);
        $query = $this->db->pdo()->prepare(
            'SELECT l.pair_no, a.account_code, l.cost_center, l.line_text
               FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id = l.account_id
              WHERE l.entry_id = ? AND l.supplier_id = ? ORDER BY l.pair_no, l.line_no'
        );
        $query->execute([(int) $entry['id'], $this->supplierId]);
        self::assertSame([
            [1, '518', 'Služby', 'První dvojice'], [1, '321', 'Dodavatelé', 'První dvojice'],
            [2, '501', 'Spotřeba', 'Druhá dvojice'], [2, '325', 'Jiný závazek', 'Druhá dvojice'],
        ], $query->fetchAll(\PDO::FETCH_NUM));
    }

    public function testEditedPairsCannotBeSilentlyRearrangedToBalance(): void
    {
        $this->setSingleFrom('2026-03-01');
        $id = $this->purchase(250.0);
        $before = $this->entryCount();
        $response = $this->postEdited($id, [
            ['pair_no' => 1, 'account_code' => '518', 'side' => 'debit', 'amount' => 100],
            ['pair_no' => 1, 'account_code' => '321', 'side' => 'credit', 'amount' => 150],
            ['pair_no' => 2, 'account_code' => '501', 'side' => 'debit', 'amount' => 150],
            ['pair_no' => 2, 'account_code' => '325', 'side' => 'credit', 'amount' => 100],
        ]);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('pair_unbalanced', $body['error']['code']);
        self::assertSame(1, $body['error']['pair_no']);
        self::assertSame($before, $this->entryCount());
    }

    public function testPreviewUsesEntryFormAtTheSelectedDate(): void
    {
        $this->setSingleFrom('2026-04-01');
        $id = $this->purchase(12_100.0);
        $composite = $this->preview($id);
        $paired = $this->preview($id, ['entry_date' => '2026-04-02']);
        self::assertSame('composite', $composite['entry_form']);
        self::assertSame([], array_column($composite['lines'], 'pair_no'));
        self::assertSame('single', $paired['entry_form']);
        self::assertSame([1, 1, 2, 2], array_column($paired['lines'], 'pair_no'));
    }

    public function testSinglePreviewKeepsInactiveProposedAccountEditable(): void
    {
        $this->setSingleFrom('2026-03-01');
        $id = $this->purchase(250.0, 'Služby', false);
        $this->db->pdo()->prepare("UPDATE chart_of_accounts SET is_active = 0 WHERE supplier_id = ? AND account_code = '321'")
            ->execute([$this->supplierId]);

        $before = $this->entryCount();
        $proposal = $this->preview($id);
        self::assertSame('single', $proposal['entry_form']);
        self::assertTrue($proposal['balanced']);
        self::assertContains('321', array_column($proposal['lines'], 'account_code'));
        self::assertSame([], array_column($proposal['lines'], 'pair_no'));
        self::assertSame($before, $this->entryCount());

        $lines = [];
        foreach ($proposal['lines'] as $line) {
            if ($line['side'] === 'debit') {
                $pairNo = intdiv(count($lines), 2) + 1;
                $lines[] = $line + ['pair_no' => $pairNo];
                $lines[] = ['account_code' => '321', 'side' => 'credit', 'amount' => $line['amount'], 'pair_no' => $pairNo];
            }
        }
        $rejected = $this->postEdited($id, $lines);
        self::assertSame(422, $rejected->getStatusCode(), (string) $rejected->getBody());
        $problem = json_decode((string) $rejected->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('account_inactive', $problem['error']['code']);
        self::assertSame($before, $this->entryCount());

        $fixed = array_map(static function (array $line): array {
            if ($line['account_code'] === '321') {
                $line['account_code'] = '325';
            }
            return $line;
        }, $lines);
        $posted = $this->postEdited($id, $fixed);
        self::assertSame(200, $posted->getStatusCode(), (string) $posted->getBody());
        self::assertSame($before + 1, $this->entryCount());
    }

    public function testPaidPurchaseCanBePreviewedAndPostedAtAnExplicitEntryDate(): void
    {
        $id = $this->purchase(12_100.0);
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "UPDATE purchase_invoices SET status = 'paid', tax_date = '2026-07-15', issue_date = '2026-11-01',
                    received_at = '2026-11-01', paid_at = '2026-11-23' WHERE id = ?"
        )->execute([$id]);
        $pdo->prepare(
            "INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, '2026-10-31')
             ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)"
        )->execute([$this->supplierId]);
        $before = $this->entryCount();
        $post = fn (array $body): Psr7Response => $this->action->postPurchase(
            $this->request('POST', '/api/accounting/journal/post-purchase/' . $id)->withParsedBody($body),
            new Psr7Response(),
            ['id' => (string) $id],
        );

        self::assertSame('2026-07-15', $this->preview($id)['entry_date']);
        $locked = $post([]);
        self::assertSame('date_locked', json_decode((string) $locked->getBody(), true)['error']['code']);
        self::assertSame($before, $this->entryCount());

        $preview = $this->preview($id, ['entry_date' => '2026-11-01']);
        self::assertSame('2026-11-01', $preview['entry_date']);
        self::assertSame('2026-07-15', $preview['document_date']);
        self::assertTrue($preview['balanced']);
        self::assertSame($before, $this->entryCount());

        $body = ['entry_date' => $preview['entry_date']];
        $posted = $post($body);
        self::assertSame(200, $posted->getStatusCode(), (string) $posted->getBody());
        $entry = json_decode((string) $posted->getBody(), true);
        self::assertSame('2026-11-01', $entry['entry_date']);
        $repeated = $post($body);
        self::assertSame($entry['id'], json_decode((string) $repeated->getBody(), true)['id']);

        $doc = $pdo->prepare('SELECT status, tax_date, issue_date, received_at, paid_at, booked_at
                              FROM purchase_invoices WHERE id = ?');
        $doc->execute([$id]);
        $row = $doc->fetch(\PDO::FETCH_ASSOC);
        self::assertNotNull($row['booked_at']);
        unset($row['booked_at']);
        self::assertSame([
            'status' => 'paid',
            'tax_date' => '2026-07-15',
            'issue_date' => '2026-11-01',
            'received_at' => '2026-11-01',
            'paid_at' => '2026-11-23',
        ], $row);
    }

    public function testPreviewRejectsInvalidEntryDates(): void
    {
        $id = $this->purchase(12_100.0);
        foreach (['2026-02-31', '1899-12-31', ['2026-11-01']] as $date) {
            self::assertSame(422, $this->call($id, ['entry_date' => $date])->getStatusCode());
        }
    }

    /** Doklad ve stavu, který zaúčtovat nelze, vrátí chybu — ne prázdný návrh. */
    public function testPreviewReportsNonPostableDocument(): void
    {
        $id = $this->purchase(12_100.0);
        $this->db->pdo()->prepare("UPDATE purchase_invoices SET status = 'draft' WHERE id = ?")->execute([$id]);

        $res = $this->call($id);

        self::assertSame(422, $res->getStatusCode());
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    private function setSingleFrom(string $date): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO accounting_entry_form_history (supplier_id, valid_from, entry_form, created_by) VALUES (?, ?, 'single', ?)"
        )->execute([$this->supplierId, $date, $this->userId]);
    }

    private function postEdited(int $id, array $lines): Psr7Response
    {
        return $this->action->postPurchase($this->request('POST', '/api/accounting/journal/post-purchase/' . $id)
            ->withParsedBody(['lines' => $lines]), new Psr7Response(), ['id' => (string) $id]);
    }

    private function purchase(float $withVat, string $description = 'Služby', bool $taxDeductible = true): int
    {
        $vat = round($withVat - $withVat / 1.21, 2);
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date,
                 due_date, received_at, currency_id, reverse_charge, vendor_snapshot,
                 total_without_vat, total_vat, total_with_vat, status, vat_classification_code,
                 vat_deduction, tax_deductible, created_by)
             VALUES (?, ?, "PP-1", "invoice", "2026-03-01", "2026-03-01", "2026-03-15", "2026-03-01",
                     ?, 0, "{}", ?, ?, ?, "received", "1", "full", ?, ?)'
        )->execute([
            $this->supplierId, $this->vendorId, $this->currencyId,
            round($withVat - $vat, 2), $vat, $withVat, $taxDeductible ? 1 : 0, $this->userId,
        ]);
        $id = (int) $this->db->pdo()->lastInsertId();

        // Bez položek nemá doklad co zaúčtovat — builder by vrátil prázdný návrh.
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, ?, 1, ?, ?, 21.00, ?, ?, ?, 1)'
        )->execute([$id, $description, round($withVat - $vat, 2), $this->vatRateId, round($withVat - $vat, 2), $vat, $withVat]);

        return $id;
    }

    /** @return array<string,mixed> */
    private function preview(int $docId, array $query = []): array
    {
        $res = $this->call($docId, $query);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $res->getBody()->rewind();

        // Json::ok zapisuje payload PŘÍMO, bez obálky `data`.
        return (array) json_decode((string) $res->getBody(), true);
    }

    private function request(string $method, string $route): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $route)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }

    private function call(int $docId, array $query = []): Psr7Response
    {
        $req = $this->request('GET', '/api/accounting/journal/posting-preview/purchase-invoices/' . $docId)
            ->withQueryParams($query);
        return ($this->action)->postingPreview($req, new Psr7Response(), [
            'source' => 'purchase-invoices',
            'id'     => (string) $docId,
        ]);
    }

    private function entryCount(): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM journal_entries WHERE supplier_id = ?');
        $stmt->execute([$this->supplierId]);

        return (int) $stmt->fetchColumn();
    }
}
