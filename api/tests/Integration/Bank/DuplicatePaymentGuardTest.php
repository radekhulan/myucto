<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Bank\DuplicatePaymentGuard;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Ruční párování pohybu s dokladem, který už kryje jiná bankovní platba.
 *
 * Reálný nález: opakované platby kartou za reklamu (stejná částka, stejný dodavatel) nabízely
 * v okně „Ručně spárovat" i faktury už spárované s jiným pohybem. Kliknutí zapsalo druhou
 * úhradu bez varování a banka zaúčtovala 321/221 podruhé. Takový doklad mezi návrhy podle
 * částky nepatří a párování projde jen po výslovném potvrzení. Ručně označené „zaplaceno"
 * bez evidované platby se dál párovat smí, pohyb ho teprve doloží.
 *
 * Izolace: rok 2099, vlastní doklady a výpisy, úklid v tearDown.
 */
#[Group('integration')]
final class DuplicatePaymentGuardTest extends TestCase
{
    private const FILE_MARKER = '__duplicate_payment_guard2099__';
    private const VS = '20998391';
    private const ISSUED_VS = '20998392';

    private Connection $db;
    private BankStatementAction $action;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private string $account = '';
    private ?string $bankCode = null;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $c = Bootstrap::buildContainer();
            $this->db = $c->get(Connection::class);
            $this->action = $c->get(BankStatementAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $cur = $pdo->query(
            "SELECT id, supplier_id, account_number, bank_code FROM currencies
              WHERE code = 'CZK' AND account_number IS NOT NULL AND account_number <> ''
              ORDER BY id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$cur) {
            $this->markTestSkipped('Chybí CZK currency s account_number.');
        }
        $this->currencyId = (int) $cur['id'];
        $this->supplierId = (int) $cur['supplier_id'];
        $this->account = (string) $cur['account_number'];
        $this->bankCode = $cur['bank_code'] !== null ? (string) $cur['bank_code'] : null;

        $this->clientId = (int) ($pdo->query("SELECT id FROM clients WHERE supplier_id = {$this->supplierId} ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->clientId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí client/user pro supplier.');
        }

        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->cleanup();
        }
    }

    public function testPurchasePaidByAnotherTransactionIsNotSuggestedAndNeedsConfirmation(): void
    {
        $piId = $this->seedPurchase(373.00, 'received');
        $this->assertMatched($this->match($this->seedTransaction(-373.00), ['purchase_invoice_id' => $piId]));
        self::assertSame('paid', $this->scalar("SELECT status FROM purchase_invoices WHERE id = {$piId}"));

        $second = $this->seedTransaction(-373.00);
        self::assertNotContains($piId, $this->candidateIds($second, 'purchase_invoice'), 'Uhrazená faktura mezi návrhy podle částky nepatří.');

        $found = $this->search($second, 'FV-2099-8391');
        self::assertTrue($found[$piId]['settled'] ?? null, 'Vyhledávání ji najde, ale označí jako uhrazenou platbou.');

        $refused = $this->match($second, ['purchase_invoice_id' => $piId]);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame(DuplicatePaymentGuard::CODE, $this->json($refused)['error']['code'] ?? null);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM payment_matches WHERE purchase_invoice_id = {$piId}"));
        self::assertSame('unmatched', $this->scalar("SELECT match_status FROM bank_transactions WHERE id = {$second}"));

        $this->assertMatched($this->match($second, ['purchase_invoice_id' => $piId, DuplicatePaymentGuard::FORCE_FIELD => true]));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM payment_matches WHERE purchase_invoice_id = {$piId}"));
    }

    public function testRematchingTheSameTransactionIsNotADuplicate(): void
    {
        $piId = $this->seedPurchase(373.00, 'received');
        $txId = $this->seedTransaction(-373.00);
        $this->assertMatched($this->match($txId, ['purchase_invoice_id' => $piId]));

        $this->assertMatched($this->match($txId, ['purchase_invoice_id' => $piId]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM payment_matches WHERE purchase_invoice_id = {$piId}"));
    }

    public function testPurchaseMarkedPaidWithoutPaymentStaysSuggestedAndMatches(): void
    {
        $piId = $this->seedPurchase(373.00, 'paid');
        $txId = $this->seedTransaction(-373.00);

        self::assertContains($piId, $this->candidateIds($txId, 'purchase_invoice'), 'Ručně označenou úhradu pohyb teprve doloží.');
        $this->assertMatched($this->match($txId, ['purchase_invoice_id' => $piId]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM payment_matches WHERE purchase_invoice_id = {$piId}"));
    }

    public function testIssuedInvoicePaidByAnotherTransactionNeedsConfirmation(): void
    {
        $invoiceId = $this->seedIssued(1500.00);
        $this->assertMatched($this->match($this->seedTransaction(1500.00, self::ISSUED_VS), ['invoice_id' => $invoiceId]));
        self::assertSame('paid', $this->scalar("SELECT status FROM invoices WHERE id = {$invoiceId}"));

        $second = $this->seedTransaction(1500.00, self::ISSUED_VS);
        self::assertNotContains($invoiceId, $this->candidateIds($second, 'invoice'));

        $refused = $this->match($second, ['invoice_id' => $invoiceId]);
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame(DuplicatePaymentGuard::CODE, $this->json($refused)['error']['code'] ?? null);
        self::assertSame('unmatched', $this->scalar("SELECT match_status FROM bank_transactions WHERE id = {$second}"));

        $this->assertMatched($this->match($second, ['invoice_id' => $invoiceId, DuplicatePaymentGuard::FORCE_FIELD => true]));
    }

    public function testIssuedInvoiceMarkedPaidManuallyIsNotADuplicate(): void
    {
        $invoiceId = $this->seedIssued(1500.00);
        $this->db->pdo()->prepare(
            "INSERT INTO invoice_payments (supplier_id, invoice_id, paid_on, amount, currency, source, created_by)
             VALUES (?, ?, '2099-06-15', 1500.00, 'CZK', 'mark_paid', ?)"
        )->execute([$this->supplierId, $invoiceId, $this->userId]);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'paid', paid_total = 1500.00 WHERE id = ?")->execute([$invoiceId]);

        $txId = $this->seedTransaction(1500.00, self::ISSUED_VS);
        self::assertContains($invoiceId, $this->candidateIds($txId, 'invoice'));
        $this->assertMatched($this->match($txId, ['invoice_id' => $invoiceId]));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $body */
    private function match(int $txId, array $body): ResponseInterface
    {
        $request = $this->request('POST', '/api/bank-transactions/' . $txId . '/match')->withParsedBody($body);
        return $this->action->manualMatch($request, new Psr7Response(), ['id' => (string) $txId]);
    }

    private function assertMatched(ResponseInterface $response): void
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @return list<int> */
    private function candidateIds(int $txId, string $type): array
    {
        $request = $this->request('GET', '/api/bank-transactions/' . $txId . '/match-candidates');
        $response = $this->action->matchCandidates($request, new Psr7Response(), ['id' => (string) $txId]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $candidates = (array) ($this->json($response)['data']['candidates'] ?? $this->json($response)['candidates'] ?? []);
        return array_values(array_map(
            static fn (array $c): int => (int) $c['id'],
            array_filter($candidates, static fn (array $c): bool => $c['type'] === $type),
        ));
    }

    /** @return array<int,array<string,mixed>> */
    private function search(int $txId, string $search): array
    {
        $request = $this->request('GET', '/api/bank-transactions/' . $txId . '/match-candidates')
            ->withQueryParams(['search' => $search]);
        $response = $this->action->matchCandidates($request, new Psr7Response(), ['id' => (string) $txId]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $out = [];
        foreach ((array) ($this->json($response)['data']['candidates'] ?? $this->json($response)['candidates'] ?? []) as $c) {
            $out[(int) $c['id']] = $c;
        }
        return $out;
    }

    private function request(string $method, string $uri): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $uri)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        return (array) json_decode((string) $response->getBody(), true);
    }

    private function scalar(string $sql): mixed
    {
        return $this->db->pdo()->query($sql)->fetchColumn();
    }

    private function cleanup(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            "DELETE pm FROM payment_matches pm
               JOIN purchase_invoices pi ON pi.id = pm.purchase_invoice_id
              WHERE pi.supplier_id = ? AND pi.varsymbol = ?"
        )->execute([$this->supplierId, self::VS]);
        $pdo->prepare(
            "DELETE p FROM invoice_payments p
               JOIN invoices i ON i.id = p.invoice_id
              WHERE i.supplier_id = ? AND i.varsymbol = ?"
        )->execute([$this->supplierId, self::ISSUED_VS]);
        $pdo->prepare(
            "DELETE je FROM journal_entries je
               JOIN bank_transactions bt ON je.source_type = 'bank' AND je.source_id = bt.id
               JOIN bank_statements bs ON bs.id = bt.statement_id
              WHERE bs.file_name LIKE ?"
        )->execute(['%' . self::FILE_MARKER . '%']);
        $pdo->prepare(
            "UPDATE bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
                SET bt.matched_invoice_id = NULL
              WHERE bs.file_name LIKE ?"
        )->execute(['%' . self::FILE_MARKER . '%']);
        $pdo->prepare('DELETE FROM bank_statements WHERE file_name LIKE ?')->execute(['%' . self::FILE_MARKER . '%']);
        $pdo->prepare('DELETE FROM purchase_invoices WHERE supplier_id = ? AND varsymbol = ?')
            ->execute([$this->supplierId, self::VS]);
        $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ? AND varsymbol = ?')
            ->execute([$this->supplierId, self::ISSUED_VS]);
    }

    private function seedPurchase(float $amount, string $status): int
    {
        $d = '2099-06-15';
        $this->db->pdo()->prepare(
            "INSERT INTO purchase_invoices
                (supplier_id, vendor_id, varsymbol, vendor_invoice_number, document_kind,
                 issue_date, tax_date, due_date, received_at, currency_id, vendor_snapshot,
                 total_without_vat, total_with_vat, status, paid_at, created_by)
             VALUES (?, ?, ?, 'FV-2099-8391', 'invoice', ?, ?, ?, ?, ?, '{}', ?, ?, ?, ?, ?)"
        )->execute([
            $this->supplierId, $this->clientId, self::VS,
            $d, $d, $d, $d, $this->currencyId, $amount, $amount, $status, $status === 'paid' ? $d : null, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function seedIssued(float $amount): int
    {
        $d = '2099-06-15';
        $this->db->pdo()->prepare(
            "INSERT INTO invoices
                (invoice_type, varsymbol, client_id, supplier_id, issue_date, tax_date, due_date,
                 currency_id, status, total_without_vat, total_with_vat, paid_total, created_by)
             VALUES ('invoice', ?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?, 0, ?)"
        )->execute([
            self::ISSUED_VS, $this->clientId, $this->supplierId, $d, $d, $d,
            $this->currencyId, $amount, $amount, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function seedTransaction(float $amount, string $vs = self::VS): int
    {
        $pdo = $this->db->pdo();
        $d = '2099-06-15';
        $marker = self::FILE_MARKER . '-' . bin2hex(random_bytes(4));
        $pdo->prepare(
            "INSERT INTO bank_statements
                (file_name, file_hash, account_number, bank_code, currency, statement_date)
             VALUES (?, ?, ?, ?, 'CZK', ?)"
        )->execute([$marker . '.gpc', hash('sha256', $marker), $this->account, $this->bankCode, $d]);
        $statementId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO bank_transactions
                (statement_id, posted_at, amount, currency, variable_symbol)
             VALUES (?, ?, ?, 'CZK', ?)"
        )->execute([$statementId, $d, $amount, $vs]);
        return (int) $pdo->lastInsertId();
    }
}
