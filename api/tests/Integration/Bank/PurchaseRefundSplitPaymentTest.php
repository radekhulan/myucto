<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Action\Bank\BankStatementAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\PostingService;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Sloučená vratka: dodavatel vrátí jednou příchozí platbou peníze za dva přijaté
 * dobropisy. Párování musí nabídnout jejich kombinaci, ručně je spárovat oba
 * (dvě alokace v payment_matches, oba dobropisy uhrazené), banka zaúčtovat 221 MD
 * celou částkou proti závazkům obou dobropisů a zrušení párování vše vrátit.
 * Dřív návrh kombinace nevznikl a sloučené párování příchozí platbu odmítalo
 * (invalid_direction).
 */
#[Group('integration')]
final class PurchaseRefundSplitPaymentTest extends TestCase
{
    private const CREDIT_A = 3097.60;
    private const CREDIT_B = 4599.21;

    private \Psr\Container\ContainerInterface $container;
    private Connection $db;
    private BankStatementAction $action;
    private int $supplierId;
    private int $userId;
    private int $czkId;
    private string $account;
    private ?string $bankCode;
    private int $vendorId;
    private int $creditA;
    private int $creditB;
    private int $invoice;
    private int $statementId;
    private int $transactionId;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje - test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->container = $container;
            $this->db = $container->get(Connection::class);
            $this->action = $container->get(BankStatementAction::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $account = $pdo->query(
            "SELECT id, supplier_id, account_number, bank_code FROM currencies
              WHERE code = 'CZK' AND account_number IS NOT NULL AND account_number <> ''
              ORDER BY id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            $this->markTestSkipped('Chybí CZK měna s účtem.');
        }
        $this->czkId = (int) $account['id'];
        $this->supplierId = (int) $account['supplier_id'];
        $this->account = (string) $account['account_number'];
        $this->bankCode = $account['bank_code'] !== null ? (string) $account['bank_code'] : null;
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $countryId = (int) ($pdo->query('SELECT id FROM countries ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->userId === 0 || $countryId === 0) {
            $this->markTestSkipped('Chybí user/country pro integrační test.');
        }

        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email,
                 language, currency_default_id, is_customer, is_vendor)
             VALUES (?, "__refund_split_vendor__", "Test 1", "Testov", "10000", ?, "", "cs", ?, 0, 1)'
        )->execute([$this->supplierId, $countryId, $this->czkId]);
        $this->vendorId = (int) $pdo->lastInsertId();
        $this->creditA = $this->purchase('RS-DOB-A', 'credit_note', -self::CREDIT_A, 'booked');
        $this->creditB = $this->purchase('RS-DOB-B', 'credit_note', -self::CREDIT_B, 'booked');
        $this->invoice = $this->purchase('RS-FA-C', 'invoice', 1000.00, 'received');
        $this->statementId = $this->statement();
        $this->transactionId = $this->transaction(self::CREDIT_A + self::CREDIT_B);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testIncomingPaymentSuggestsCombinationOfPurchaseCreditNotes(): void
    {
        $pair = $this->refundPair($this->suggestions([]));
        self::assertNotSame([], $pair, 'Příchozí vratka musí nabídnout součet dvou přijatých dobropisů.');
        self::assertSame('purchase_invoice', $pair['document_type'] ?? null);
        self::assertTrue($pair['refund'] ?? false);
        self::assertEqualsWithDelta(self::CREDIT_A + self::CREDIT_B, (float) $pair['total'], 0.001);

        $anchored = $this->suggestions(['purchase_invoice_id' => $this->creditA]);
        self::assertNotSame([], $this->refundPair($anchored), 'Kotva na přijatý dobropis musí dohledat druhý dobropis.');
        foreach ($anchored as $suggestion) {
            self::assertContains($this->creditA, self::ids($suggestion));
        }
    }

    public function testManualRefundSplitAllocatesPostsAndUnmatchRestores(): void
    {
        $this->postCreditNote($this->creditA, self::CREDIT_A);
        $this->postCreditNote($this->creditB, self::CREDIT_B);

        $result = $this->match([$this->creditA, $this->creditB]);
        self::assertSame(200, $result['status'], json_encode($result['body']));
        self::assertTrue($result['body']['split'] ?? false);
        self::assertSame(
            [$this->creditA => self::CREDIT_A, $this->creditB => self::CREDIT_B],
            $this->allocations(),
        );
        self::assertSame(['paid', 'paid'], $this->creditStatuses());

        $preview = $this->container->get(BankPostingService::class)
            ->previewTransaction($this->supplierId, $this->transactionId);
        self::assertNull($preview['reason'] ?? null, json_encode($preview));
        $debit = array_values(array_filter($preview['lines'], static fn (array $l): bool => $l['side'] === 'debit'));
        $credit = array_values(array_filter($preview['lines'], static fn (array $l): bool => $l['side'] === 'credit'));
        self::assertCount(1, $debit, json_encode($preview['lines']));
        self::assertStringStartsWith('221', (string) $debit[0]['account_code']);
        self::assertEqualsWithDelta(self::CREDIT_A + self::CREDIT_B, (float) $debit[0]['amount'], 0.001);
        self::assertCount(2, $credit, json_encode($preview['lines']));
        $creditAmounts = array_map(static fn (array $l): float => round((float) $l['amount'], 2), $credit);
        sort($creditAmounts);
        self::assertSame([self::CREDIT_A, self::CREDIT_B], $creditAmounts);
        foreach ($credit as $line) {
            self::assertStringStartsWith('321', (string) $line['account_code'], 'Vratka vyrovnává závazek dobropisu.');
        }

        $unmatch = $this->unmatch();
        self::assertSame(200, $unmatch['status'], json_encode($unmatch['body']));
        self::assertSame([], $this->allocations());
        self::assertSame(['booked', 'booked'], $this->creditStatuses());
    }

    public function testMixingPurchaseInvoiceIntoRefundIsRejectedAtomically(): void
    {
        $result = $this->match([$this->creditA, $this->invoice]);
        self::assertSame(409, $result['status'], json_encode($result['body']));
        self::assertSame('refund_split_mixed', $result['body']['error']['code'] ?? null);
        self::assertSame([], $this->allocations());
        self::assertSame(['booked', 'booked'], $this->creditStatuses());
    }

    public function testRefundSumMustMatchPaymentAmount(): void
    {
        $this->db->pdo()->prepare('UPDATE bank_transactions SET amount = 7000.00 WHERE id = ?')
            ->execute([$this->transactionId]);

        self::assertSame([], $this->refundPair($this->suggestions([])));
        $result = $this->match([$this->creditA, $this->creditB]);
        self::assertSame(409, $result['status'], json_encode($result['body']));
        self::assertSame('sum_mismatch', $result['body']['error']['code'] ?? null);
        self::assertSame([], $this->allocations());
    }

    public function testOutgoingPaymentRejectsPurchaseCreditNotes(): void
    {
        $this->db->pdo()->prepare('UPDATE bank_transactions SET amount = ? WHERE id = ?')
            ->execute([-(self::CREDIT_A + self::CREDIT_B), $this->transactionId]);

        self::assertSame([], $this->refundPair($this->suggestions([])));
        $result = $this->match([$this->creditA, $this->creditB]);
        self::assertSame(409, $result['status'], json_encode($result['body']));
        self::assertSame('purchase_credit_refund_requires_incoming', $result['body']['error']['code'] ?? null);
        self::assertSame([], $this->allocations());
    }

    private function purchase(string $number, string $kind, float $amount, string $status): int
    {
        $date = '2099-06-10';
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoices
                (supplier_id, vendor_id, vendor_invoice_number, vendor_snapshot, document_kind, vat_deduction,
                 issue_date, tax_date, due_date, received_at, currency_id, exchange_rate, exchange_rate_date,
                 reverse_charge, is_fixed_asset, total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, ?, "{}", ?, "full", ?, ?, ?, ?, ?, 1, ?, 0, 0, ?, 0, ?, ?, ?)'
        )->execute([
            $this->supplierId, $this->vendorId, $number, $kind, $date, $date, $date, $date,
            $this->czkId, $date, $amount, $amount, $status, $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Předpis dobropisu: závazek 321 snížený (MD) proti nákladu. */
    private function postCreditNote(int $id, float $amount): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->db->pdo()->prepare(
            "INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             SELECT ?, 2099, '2099-01-01', '2099-12-31', 'open' FROM DUAL
              WHERE NOT EXISTS (SELECT 1 FROM accounting_periods WHERE supplier_id = ? AND fiscal_year = 2099)"
        )->execute([$this->supplierId, $this->supplierId]);
        $this->container->get(PostingService::class)->postDocument($this->supplierId, 'purchase_invoice', $id, [
            ['account_code' => '321', 'side' => 'debit', 'amount' => $amount],
            ['account_code' => '518', 'side' => 'credit', 'amount' => $amount],
        ], ['entry_date' => '2099-06-10', 'posted' => true]);
    }

    private function statement(): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO bank_statements
                (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date, imported_by)
             VALUES (?, ?, ?, ?, ?, "CZK", "2099-06-15", ?)'
        )->execute([
            $this->supplierId,
            '__refund_split__' . bin2hex(random_bytes(6)) . '.gpc',
            hash('sha256', bin2hex(random_bytes(16))),
            $this->account,
            $this->bankCode,
            $this->userId,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    private function transaction(float $amount): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO bank_transactions
                (statement_id, source, posted_at, amount, currency, variable_symbol, counterparty_name, match_status)
             VALUES (?, "statement", "2099-06-15", ?, "CZK", "0", "Dodavatel vratka", "unmatched")'
        )->execute([$this->statementId, round($amount, 2)]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    private function suggestions(array $query): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/bank-transactions/' . $this->transactionId . '/split-suggestions')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withQueryParams($query);
        $response = $this->action->splitSuggestions($request, new Psr7Response(), ['id' => (string) $this->transactionId]);
        $response->getBody()->rewind();
        $body = json_decode((string) $response->getBody(), true) ?: [];
        return $body['suggestions'] ?? [];
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function match(array $ids): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/bank-transactions/' . $this->transactionId . '/match')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody(['purchase_invoice_ids' => $ids]);
        $response = $this->action->manualMatch($request, new Psr7Response(), ['id' => (string) $this->transactionId]);
        $response->getBody()->rewind();
        $body = json_decode((string) $response->getBody(), true) ?: [];
        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function unmatch(): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/bank-transactions/' . $this->transactionId . '/unmatch')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $response = $this->action->unmatch($request, new Psr7Response(), ['id' => (string) $this->transactionId]);
        $response->getBody()->rewind();
        $body = json_decode((string) $response->getBody(), true) ?: [];
        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    /** @param list<array<string,mixed>> $suggestions @return array<string,mixed> */
    private function refundPair(array $suggestions): array
    {
        $expected = [$this->creditA, $this->creditB];
        sort($expected);
        foreach ($suggestions as $suggestion) {
            $ids = self::ids($suggestion);
            sort($ids);
            if ($ids === $expected) {
                return $suggestion;
            }
        }
        return [];
    }

    /** @param array<string,mixed> $suggestion @return list<int> */
    private static function ids(array $suggestion): array
    {
        return array_map(static fn (array $invoice): int => (int) $invoice['id'], $suggestion['invoices'] ?? []);
    }

    /** @return array<int,float> */
    private function allocations(): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT purchase_invoice_id, amount FROM payment_matches WHERE bank_transaction_id = ? ORDER BY purchase_invoice_id'
        );
        $stmt->execute([$this->transactionId]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['purchase_invoice_id']] = round((float) $row['amount'], 2);
        }
        return $result;
    }

    /** @return list<string> */
    private function creditStatuses(): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT status FROM purchase_invoices WHERE id IN (?, ?) ORDER BY id');
        $stmt->execute([$this->creditA, $this->creditB]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
