<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * GET /api/bank-match-suggestions?statement_ids=… — návrhy párování pro více výpisů
 * jedním požadavkem. Stránka Banka → Všechny pohyby se dřív ptala po jednom výpisu
 * a ve více oknech plochy narážela na limit čtení (429).
 */
final class BankMatchSuggestionsBatchTest extends TestCase
{
    private PDO $pdo;
    private BankStatementAction $bank;
    private int $supplier;
    private int $otherSupplier;
    private int $user;
    private int $invoice;
    private int $purchase;
    /** @var array<string,int> */
    private array $statements = [];
    /** @var array<string,int> */
    private array $transactions = [];
    /** @var array<string,int> */
    private array $suggestions = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->exec('SET SESSION sql_mode = \'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION\'');
        $this->pdo->beginTransaction();

        $country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ'")->fetchColumn();
        $vat = (int) $this->pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $baselineCurrency = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $country);
        self::assertGreaterThan(0, $vat);
        self::assertGreaterThan(0, $baselineCurrency);

        $this->supplier = $this->supplier($country, $vat, $baselineCurrency);
        $this->otherSupplier = $this->supplier($country, $vat, $baselineCurrency);
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
            VALUES (?, 'CZK', 'Synthetic batch bank', 'Kč', 'Koruna', 'Crown', '1000000005', '0100')")->execute([$this->supplier]);
        $currency = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role) VALUES (?, ?, 'Synthetic batch user', 'client')")
            ->execute(['bank-batch-' . bin2hex(random_bytes(8)) . '@example.invalid', str_repeat('x', 60)]);
        $this->user = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id, is_customer, is_vendor)
            VALUES (?, 'Synthetic batch partner', 'Test 1', 'Testov', '00000', ?, 'partner@example.invalid', ?, 1, 1)")
            ->execute([$this->supplier, $country, $currency]);
        $partner = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, client_id, varsymbol, issue_date, tax_date, due_date, currency_id, status, total_without_vat, total_with_vat, created_by)
            VALUES (?, ?, '1700001', '2099-06-15', '2099-06-15', '2099-06-15', ?, 'issued', 1000, 1000, ?)")
            ->execute([$this->supplier, $partner, $currency, $this->user]);
        $this->invoice = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO purchase_invoices (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
            issue_date, tax_date, due_date, received_at, currency_id, total_without_vat, total_with_vat, status, created_by)
            VALUES (?, ?, 'SYNTH-170-P', '{}', 'invoice', 'full', '2099-06-15', '2099-06-15', '2099-06-15', '2099-06-15', ?, 1000, 1000, 'received', ?)")
            ->execute([$this->supplier, $partner, $currency, $this->user]);
        $this->purchase = (int) $this->pdo->lastInsertId();

        foreach (['a' => $this->supplier, 'b' => $this->supplier, 'c' => $this->supplier, 'foreign' => $this->otherSupplier] as $key => $owner) {
            $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, source, file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
                VALUES (?, 'gpc', ?, ?, '1000000005', '0100', 'CZK', '2099-06-15', 1)")
                ->execute([$owner, 'synthetic-batch-' . $key . '.gpc', hash('sha256', random_bytes(16))]);
            $this->statements[$key] = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, description)
                VALUES (?, '2099-06-15', 1000, 'CZK', '1700001', 'Synthetic batch movement')")->execute([$this->statements[$key]]);
            $this->transactions[$key] = (int) $this->pdo->lastInsertId();
        }

        $this->suggestions['a'] = $this->suggestion($this->supplier, 'a', [['type' => 'invoice', 'invoice_id' => $this->invoice, 'score' => 0.9]]);
        $this->suggestions['b'] = $this->suggestion($this->supplier, 'b', [['type' => 'purchase_invoice', 'purchase_invoice_id' => $this->purchase, 'score' => 0.8]]);
        $this->suggestions['c'] = $this->suggestion($this->supplier, 'c', [['type' => 'invoice', 'invoice_id' => $this->invoice, 'score' => 0.7]]);
        $this->pdo->prepare("UPDATE bank_match_suggestions SET status = 'rejected' WHERE id = ?")->execute([$this->suggestions['c']]);
        $this->suggestions['foreign'] = $this->suggestion($this->otherSupplier, 'foreign', []);

        $this->bank = $container->get(BankStatementAction::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testBatchReturnsPendingSuggestionsOfSeveralStatementsInSingleStatementShape(): void
    {
        $ids = implode(',', [$this->statements['a'], $this->statements['b'], $this->statements['c']]);
        [$status, $body] = $this->batch($this->staff(), $ids);

        self::assertSame(200, $status);
        self::assertSame(
            [$this->suggestions['a'], $this->suggestions['b']],
            array_column($body['suggestions'], 'id'),
        );
        self::assertSame($this->transactions['b'], $body['suggestions'][1]['bank_transaction_id']);

        // Tvar i obsah dat jsou totožné se stávajícím endpointem jednoho výpisu.
        $single = [];
        foreach (['a', 'b', 'c'] as $key) {
            $response = $this->bank->matchSuggestions($this->staff(), new Response(), ['id' => $this->statements[$key]]);
            self::assertSame(200, $response->getStatusCode());
            array_push($single, ...json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['suggestions']);
        }
        self::assertSame($single, $body['suggestions']);
    }

    public function testForeignStatementsAreSilentlySkipped(): void
    {
        [$status, $body] = $this->batch($this->staff(), $this->statements['foreign'] . ',' . $this->statements['a']);
        self::assertSame(200, $status);
        self::assertSame([$this->suggestions['a']], array_column($body['suggestions'], 'id'));

        [$status, $body] = $this->batch($this->staff(), (string) $this->statements['foreign']);
        self::assertSame(200, $status);
        self::assertSame([], $body['suggestions']);

        // Druhá firma vidí jen svůj výpis, i když se ptá i na cizí.
        [$status, $body] = $this->batch($this->staff($this->otherSupplier), $this->statements['a'] . ',' . $this->statements['foreign']);
        self::assertSame(200, $status);
        self::assertSame([$this->suggestions['foreign']], array_column($body['suggestions'], 'id'));
    }

    public function testClientRoleSeesOnlySuggestionsWithReadableCandidates(): void
    {
        $ids = $this->statements['a'] . ',' . $this->statements['b'];
        [, $body] = $this->batch($this->client(['bank' => 1, 'invoices' => 1]), $ids);
        self::assertSame([$this->suggestions['a']], array_column($body['suggestions'], 'id'));

        [, $body] = $this->batch($this->client(['bank' => 1, 'invoices' => 1, 'purchase_invoices' => 1]), $ids);
        self::assertSame([$this->suggestions['a'], $this->suggestions['b']], array_column($body['suggestions'], 'id'));
    }

    public function testInvalidOrOversizedInputIsValidationError(): void
    {
        foreach (['', 'abc', '1,-2', '0', '1;2'] as $raw) {
            self::assertSame(422, $this->batch($this->staff(), $raw)[0], $raw);
        }
        $tooMany = implode(',', range(1, BankStatementAction::MATCH_SUGGESTIONS_BATCH_LIMIT + 1));
        self::assertSame(422, $this->batch($this->staff(), $tooMany)[0]);
        self::assertSame(200, $this->batch($this->staff(), [(string) $this->statements['a']])[0]);
    }

    /**
     * Návrh uložený při importu nabízel tři faktury stejné částky; dvě mezitím uhradil
     * jiný pohyb. Čtení musí vrátit jen tu neuhrazenou jako doporučenou, s indexem
     * z uloženého návrhu, aby potvrzení spárovalo právě ji.
     */
    public function testPaidCandidatesDropOutAndSoleUnpaidIsRecommended(): void
    {
        $paidA = $this->issuedInvoice('1700101', 'paid', 1000);
        $paidB = $this->issuedInvoice('1700102', 'issued', 1000, paidTotal: 1000);
        $open = $this->issuedInvoice('1700103', 'issued', 1000);
        $candidate = static fn (int $invoiceId, float $score): array => [
            'type' => 'invoice', 'invoice_id' => $invoiceId, 'invoice_ids' => null, 'purchase_invoice_id' => null,
            'score' => $score, 'signals' => ['amount_remaining' => 0.3, 'due_proximity' => 0.05], 'flags' => [],
            'fee_amount' => null, 'overpayment_amount' => null,
            'display' => ['ref' => 'SYN-' . $invoiceId, 'party' => null, 'amount' => 1000.0, 'currency' => 'CZK', 'due_date' => '2099-06-15', 'paid' => false],
        ];
        $this->pdo->prepare('UPDATE bank_match_suggestions SET candidates_json = ?, top_score = 0.35, margin = 0 WHERE id = ?')->execute([
            json_encode([$candidate($paidA, 0.35), $candidate($paidB, 0.35), $candidate($open, 0.35)], JSON_THROW_ON_ERROR),
            $this->suggestions['a'],
        ]);

        [$status, $body] = $this->batch($this->staff(), (string) $this->statements['a']);
        self::assertSame(200, $status);
        $candidates = $body['suggestions'][0]['candidates'];
        self::assertCount(1, $candidates);
        self::assertSame($open, $candidates[0]['invoice_id']);
        self::assertSame(2, $candidates[0]['index']);
        self::assertTrue($candidates[0]['recommended']);
        self::assertArrayHasKey('amount_remaining', $candidates[0]['signals']);
        self::assertNull($body['suggestions'][0]['margin']);

        // Endpoint jednoho výpisu přepočítává stejně.
        $single = $this->bank->matchSuggestions($this->staff(), new Response(), ['id' => $this->statements['a']]);
        self::assertSame($body['suggestions'], json_decode((string) $single->getBody(), true, flags: JSON_THROW_ON_ERROR)['suggestions']);

        // Částečná úhrada: zůstatek už pohybu neodpovídá, důvod „částka odpovídá zbývající částce" zmizí.
        $this->pdo->prepare('UPDATE invoices SET paid_total = 400 WHERE id = ?')->execute([$open]);
        [, $body] = $this->batch($this->staff(), (string) $this->statements['a']);
        $candidates = $body['suggestions'][0]['candidates'];
        self::assertSame(600.0, (float) $candidates[0]['display']['amount']);
        self::assertArrayNotHasKey('amount_remaining', $candidates[0]['signals']);
        self::assertSame(0.05, $candidates[0]['score']);

        // Uhrazený poslední kandidát: návrh se nenabízí vůbec.
        $this->pdo->prepare("UPDATE invoices SET status = 'paid', paid_total = 1000 WHERE id = ?")->execute([$open]);
        self::assertSame([], $this->batch($this->staff(), (string) $this->statements['a'])[1]['suggestions']);
    }

    private function issuedInvoice(string $vs, string $status, float $amount, float $paidTotal = 0.0): int
    {
        $client = (int) $this->pdo->query('SELECT client_id FROM invoices WHERE id = ' . $this->invoice)->fetchColumn();
        $currency = (int) $this->pdo->query('SELECT currency_id FROM invoices WHERE id = ' . $this->invoice)->fetchColumn();
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, client_id, varsymbol, issue_date, tax_date, due_date, currency_id, status, total_without_vat, total_with_vat, paid_total, created_by)
            VALUES (?, ?, ?, '2099-06-15', '2099-06-15', '2099-06-15', ?, ?, ?, ?, ?, ?)")
            ->execute([$this->supplier, $client, $vs, $currency, $status, $amount, $amount, $paidTotal, $this->user]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param string|list<string> $statementIds */
    private function batch(ServerRequestInterface $request, string|array $statementIds): array
    {
        $response = $this->bank->matchSuggestionsBatch($request->withQueryParams(['statement_ids' => $statementIds]), new Response());
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function staff(?int $supplier = null): ServerRequestInterface
    {
        return $this->request($supplier)
            ->withAttribute('auth.effective_role', new EffectiveRole(9, 'Synthetic staff', 'staff', true, ['bank' => 1]));
    }

    /** @param array<string,int> $permissions */
    private function client(array $permissions): ServerRequestInterface
    {
        return $this->request()
            ->withAttribute('auth.effective_role', new EffectiveRole(0, 'Synthetic bank client', 'client', true, $permissions));
    }

    private function request(?int $supplier = null): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/api/bank-match-suggestions')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->user, 'role' => 'client'])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier ?? $this->supplier);
    }

    private function supplier(int $country, int $vat, int $currency): int
    {
        $this->pdo->prepare("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, auto_send_reminders)
            VALUES ('Synthetic batch bank', 'Test 1', 'Testov', '00000', ?, 'bank@example.invalid', ?, ?, 0)")->execute([$country, $currency, $vat]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<array<string,mixed>> $candidates */
    private function suggestion(int $supplier, string $key, array $candidates): int
    {
        $this->pdo->prepare("INSERT INTO bank_match_suggestions (supplier_id, bank_transaction_id, kind, reason, candidates_json, top_score)
            VALUES (?, ?, 'single', 'no_vs', ?, 0.9)")->execute([$supplier, $this->transactions[$key], json_encode($candidates, JSON_THROW_ON_ERROR)]);
        return (int) $this->pdo->lastInsertId();
    }
}
