<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Bank;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\IssuedBankRematch;
use MyInvoice\Service\Bank\Match\MatchCandidateProvider;
use MyInvoice\Service\Bank\Match\MatchSuggestionService;
use MyInvoice\Tests\Support\HiddenOuterTransaction;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Platby, které neodpovídají jedné faktuře (výplata z terminálu, průběžná úhrada souhrnné
 * faktury), a platby, které do aplikace dorazily dřív než faktura.
 */
#[Group('integration')]
final class PayoutSuggestionTest extends TestCase
{
    private Connection $db;
    private PDO $pdo;
    private MatchCandidateProvider $provider;
    private MatchSuggestionService $suggestions;
    private IssuedBankRematch $rematch;
    private int $supplier;
    private int $currency;
    private int $country;
    private int $user;
    private int $statement;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $this->provider = $container->get(MatchCandidateProvider::class);
        $this->suggestions = $container->get(MatchSuggestionService::class);
        $this->rematch = $container->get(IssuedBankRematch::class);

        $this->country = (int) $this->pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ'")->fetchColumn();
        $vat = (int) $this->pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $baseline = (int) $this->pdo->query('SELECT id FROM currencies ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
            VALUES ('Synthetic payout firm', 'Test 1', 'Testov', '00000', ?, 'payout@example.invalid', ?, ?)")->execute([$this->country, $baseline, $vat]);
        $this->supplier = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
            VALUES (?, 'CZK', 'Synthetic payout bank', 'Kč', 'Koruna', 'Crown', '9990562280', '0100')")->execute([$this->supplier]);
        $this->currency = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role) VALUES (?, ?, 'Synthetic payout user', 'client')")
            ->execute(['payout-' . bin2hex(random_bytes(8)) . '@example.invalid', str_repeat('x', 60)]);
        $this->user = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, source, file_name, file_hash, account_number, bank_code, currency, statement_date, transaction_count)
            VALUES (?, 'gpc', 'synthetic-payout.gpc', ?, '9990562280', '0100', 'CZK', '2099-06-30', 1)")
            ->execute([$this->supplier, hash('sha256', random_bytes(16))]);
        $this->statement = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            HiddenOuterTransaction::uninstall($this->db);
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }

    public function testTerminalPayoutOffersAndPaysInvoicesOfDifferentCustomersWithFee(): void
    {
        $first = $this->invoice($this->client('Prvni'), 1700.00, '2099-06-15');
        $second = $this->invoice($this->client('Druhy'), 2300.00, '2099-06-15');
        $otherDay = $this->invoice($this->client('Treti'), 900.00, '2099-06-14');
        $tx = $this->transaction(3949.20, '2099-06-17', 'Synteticka banka', 'Příchozí úhrada 15-06-99 T4000,00 -P50,80');

        $candidates = $this->provider->candidatesFor($this->supplier, $this->row($tx));

        self::assertSame([$first, $second], $candidates[0]['invoice_ids'] ?? null, (string) json_encode($candidates));
        self::assertSame(50.80, $candidates[0]['fee_amount']);
        self::assertFalse($candidates[0]['deterministic_core'], 'Výplata se nepáruje bez potvrzení.');

        $result = $this->suggestions->afterMatch($tx, ['status' => 'unmatched', 'reason' => 'no_vs']);
        self::assertArrayHasKey('match_suggestion_id', $result);
        HiddenOuterTransaction::install($this->db);
        $accepted = $this->suggestions->accept((int) $result['match_suggestion_id'], $this->supplier, $this->user, 0);

        self::assertSame([$first, $second], $accepted['invoice_ids']);
        self::assertSame('paid', $this->invoiceStatus($first));
        self::assertSame('paid', $this->invoiceStatus($second));
        self::assertSame('issued', $this->invoiceStatus($otherDay));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM bank_counterparty_map WHERE supplier_id = {$this->supplier}")->fetchColumn(),
            'Účet zpracovatele se nesmí naučit jako účet odběratele.');
    }

    public function testPayoutPicksOnlyInvoicesPaidTheSameWay(): void
    {
        $card = $this->invoice($this->client('Kartou'), 1000.00, '2099-06-15', 'card');
        $this->invoice($this->client('Prevodem'), 777.00, '2099-06-15');
        $tx = $this->transaction(985.00, '2099-06-16', 'GLOBAL PAYMENTS S.R.O.', null);

        $candidates = $this->provider->candidatesFor($this->supplier, $this->row($tx));

        self::assertSame($card, $candidates[0]['invoice_id'] ?? null, (string) json_encode($candidates));
        self::assertSame(15.0, $candidates[0]['fee_amount']);
    }

    public function testShortPaymentFromCustomerIsNotTreatedAsPayout(): void
    {
        $this->invoice($this->client('Bezny'), 1000.00, '2099-06-15');
        $tx = $this->transaction(985.00, '2099-06-16', 'Obycejny odberatel', null);

        self::assertSame([], $this->provider->candidatesFor($this->supplier, $this->row($tx)));
    }

    public function testRepeatedPayerIsOfferedTheMonthlyInvoiceOfTheSameCustomer(): void
    {
        $client = $this->client('Souhrn');
        $may = $this->invoice($client, 5000.00, '2099-05-31');
        foreach (['2099-05-10', '2099-05-20'] as $day) {
            $paid = $this->transaction(100.00, $day, 'Prubezny platce', null, '777000');
            $this->pdo->prepare("INSERT INTO invoice_payments (supplier_id, invoice_id, amount, currency, paid_on, source, bank_transaction_id) VALUES (?, ?, 100, 'CZK', ?, 'bank', ?)")
                ->execute([$this->supplier, $may, $day, $paid]);
        }
        $june = $this->invoice($client, 6000.00, '2099-06-30');
        $this->invoice($this->client('Jiny'), 8000.00, '2099-06-30');
        $tx = $this->transaction(321.45, '2099-06-12', 'Prubezny platce', null, '777000');

        $candidates = $this->provider->candidatesFor($this->supplier, $this->row($tx));

        self::assertSame($june, $candidates[0]['invoice_id'] ?? null, (string) json_encode($candidates));
        self::assertContains('partial_payment', $candidates[0]['flags']);
        self::assertCount(1, $candidates);
    }

    public function testExactAmountIsFoundBeyondTheNearestThreeHundredDocuments(): void
    {
        $client = $this->client('Starsi');
        $old = $this->invoice($client, 1234.56, '2099-04-01');
        for ($i = 0; $i < 300; $i++) $this->invoice($client, 10.0 + $i, '2099-06-15');
        $tx = $this->transaction(1234.56, '2099-06-16', 'Bez symbolu', null);

        $candidates = $this->provider->candidatesFor($this->supplier, $this->row($tx));

        self::assertSame($old, $candidates[0]['invoice_id'] ?? null);
    }

    public function testPaymentReceivedBeforeInvoiceIsMatchedAfterIssue(): void
    {
        $tx = $this->transaction(1500.00, '2099-06-10', 'Odberatel', null, null, '990601');
        $unrelated = $this->transaction(77.00, '2099-06-10', 'Nekdo jiny', null, null, '123');
        $invoice = $this->invoice($this->client('Pozdni'), 1500.00, '2099-06-15', 'bank_transfer', '990601');
        HiddenOuterTransaction::install($this->db);

        $result = $this->rematch->afterIssued($this->supplier, [$invoice], $this->user);

        self::assertSame(['considered' => 1, 'newly_matched' => 1], $result);
        self::assertSame('paid', $this->invoiceStatus($invoice));
        self::assertSame('auto_exact', $this->matchStatus($tx));
        self::assertSame('unmatched', $this->matchStatus($unrelated));
        self::assertSame(['considered' => 0, 'newly_matched' => 0], $this->rematch->afterIssued($this->supplier, [$invoice], $this->user));
    }

    private function client(string $name): int
    {
        $this->pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, currency_default_id, is_customer, is_vendor)
            VALUES (?, ?, 'Test 1', 'Testov', '00000', ?, 'x@example.invalid', ?, 1, 0)")->execute([$this->supplier, 'Synthetic ' . $name, $this->country, $this->currency]);
        return (int) $this->pdo->lastInsertId();
    }

    private function invoice(int $client, float $amount, string $date, string $method = 'bank_transfer', ?string $vs = null): int
    {
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, client_id, varsymbol, issue_date, tax_date, due_date, currency_id, status, total_without_vat, total_with_vat, payment_method, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?, ?, ?)")
            ->execute([$this->supplier, $client, $vs ?? '99880' . (++$this->sequence), $date, $date, $date, $this->currency, $amount, $amount, $method, $this->user]);
        return (int) $this->pdo->lastInsertId();
    }

    private function transaction(float $amount, string $date, string $name, ?string $description, ?string $account = null, ?string $vs = null): int
    {
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, counterparty_name, counterparty_account, counterparty_bank, description)
            VALUES (?, ?, ?, 'CZK', ?, ?, ?, ?, ?)")->execute([$this->statement, $date, $amount, $vs, $name, $account, $account === null ? null : '0100', $description]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        return (array) $this->pdo->query("SELECT * FROM bank_transactions WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
    }

    private function invoiceStatus(int $invoice): string
    {
        return (string) $this->pdo->query("SELECT status FROM invoices WHERE id = {$invoice}")->fetchColumn();
    }

    private function matchStatus(int $tx): string
    {
        return (string) $this->pdo->query("SELECT match_status FROM bank_transactions WHERE id = {$tx}")->fetchColumn();
    }
}
