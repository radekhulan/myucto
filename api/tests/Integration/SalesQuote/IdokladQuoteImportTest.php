<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\SalesQuote;

use MyInvoice\Service\Import\IdokladImportService;
use MyInvoice\Service\SalesQuote\QuoteException;
use MyInvoice\Service\SalesQuote\QuoteInvoiceService;
use MyInvoice\Service\SalesQuote\QuoteOrderService;
use MyInvoice\Service\SalesQuote\QuoteWorkflow;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Převzetí cenové nabídky z iDokladu (SalesOrders) do `sales_quotes`. Syntetická data.
 */
#[Group('integration')]
final class IdokladQuoteImportTest extends StockTestCase
{
    private const PARTNER = 777001;

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->supplierIds as $sid) {
                $this->db->pdo()->prepare('DELETE FROM sales_quotes WHERE supplier_id = ?')->execute([$sid]);
                $this->db->pdo()->prepare('DELETE FROM sales_quote_counters WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function order(int $id, string $number, int $sent): array
    {
        return [
            'Id' => $id, 'DocumentNumber' => $number, 'PartnerId' => self::PARTNER,
            'DateOfIssue' => '2026-03-05T00:00:00', 'DateOfExpiration' => '2026-04-05T00:00:00',
            'PurchaserSentStatus' => $sent, 'State' => 0, 'Description' => 'Syntetická nabídka', 'Note' => 'Poznámka k nabídce',
            'Items' => [
                ['Name' => 'Položka A', 'Amount' => 2.0, 'Unit' => 'ks', 'VatRate' => 21.0,
                 'Prices' => ['TotalWithoutVat' => 1000.0, 'TotalVat' => 210.0, 'TotalWithVat' => 1210.0]],
            ],
        ];
    }

    private function importOne(int $sid, array $order): int
    {
        $service = $this->container->get(IdokladImportService::class);
        $method = new \ReflectionMethod($service, 'createQuoteFromIdoklad');
        return (int) $method->invoke($service, $order, $sid, $this->userId);
    }

    private function prepareSupplier(): int
    {
        $sid = $this->createSupplier(stockEnabled: false);
        $clientId = $this->client($sid);
        $this->db->pdo()->prepare('UPDATE clients SET idoklad_id = ? WHERE id = ?')->execute([self::PARTNER, $clientId]);
        return $sid;
    }

    public function testQuoteKeepsOriginalNumberDateStatusAndDoesNotConsumeSeries(): void
    {
        $sid = $this->prepareSupplier();

        $id = $this->importOne($sid, $this->order(9001, 'CN20260001', 1));

        $row = $this->db->pdo()->query("SELECT * FROM sales_quotes WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('CN20260001', $row['quote_number']);
        self::assertSame(9001, (int) $row['idoklad_id']);
        self::assertSame('sent', $row['status']);
        self::assertSame('2026-03-05 12:00:00', $row['created_at']);
        self::assertSame('2026-04-05', $row['valid_until']);
        self::assertSame('1000.00', $row['total_without_vat']);
        self::assertSame('1210.00', $row['total_with_vat']);

        $version = $this->db->pdo()->query("SELECT status, created_at FROM sales_quote_versions WHERE quote_id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['status' => 'sent', 'created_at' => '2026-03-05 12:00:00'], $version);

        $counters = $this->db->pdo()->prepare('SELECT COUNT(*) FROM sales_quote_counters WHERE supplier_id = ?');
        $counters->execute([$sid]);
        self::assertSame(0, (int) $counters->fetchColumn(), 'Převzatá nabídka nesmí spotřebovat číslo z řady NAB-RRRR-NNNN.');
    }

    public function testUnsentQuoteIsDraftAndSameIdokladIdCannotBeStoredTwice(): void
    {
        $sid = $this->prepareSupplier();

        $id = $this->importOne($sid, $this->order(9002, 'CN20260002', 0));
        self::assertSame('draft', $this->db->pdo()->query("SELECT status FROM sales_quotes WHERE id = {$id}")->fetchColumn());

        $this->expectException(\PDOException::class);
        $this->importOne($sid, $this->order(9002, 'CN20260003', 0));
    }

    public function testUnknownPartnerFailsWithoutCreatingQuote(): void
    {
        $sid = $this->createSupplier(stockEnabled: false);

        try {
            $this->importOne($sid, $this->order(9003, 'CN20260004', 0));
            self::fail('Chybějící klient musí skončit chybou.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('nenalezen', $e->getMessage());
        }
        $count = $this->db->pdo()->prepare('SELECT COUNT(*) FROM sales_quotes WHERE supplier_id = ?');
        $count->execute([$sid]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    /** @return array<string,mixed> běžná nabídka, jakou zakládá formulář */
    private function ownQuote(int $sid, int $clientId): array
    {
        return [
            'title' => 'Vlastní nabídka', 'client_id' => $clientId, 'currency_id' => $this->currencyIdFor($sid),
            'valid_until' => '2099-01-31', 'language' => 'cs',
            'sections' => [['title' => 'Cena', 'kind' => 'required', 'markdown' => 'Text', 'items' => [
                ['kind' => 'work', 'description' => 'Práce', 'quantity' => 1, 'unit' => 'ks', 'unit_price' => 100, 'vat_rate' => 0],
            ]]],
        ];
    }

    public function testImportedSeriesNumberIsSkippedByNewQuotesIncludingConcurrentOnes(): void
    {
        $sid = $this->prepareSupplier();
        $year = date('Y');
        $this->importOne($sid, $this->order(9010, "NAB-{$year}-0001", 0));
        $this->importOne($sid, $this->order(9011, "NAB-{$year}-0002", 0));
        $clientId = (int) $this->db->pdo()->query("SELECT id FROM clients WHERE supplier_id = {$sid} AND idoklad_id = " . self::PARTNER)->fetchColumn();
        $payload = (string) json_encode($this->ownQuote($sid, $clientId));

        $startAt = (string) (microtime(true) + 3);
        $workers = [];
        foreach ([1, 2] as $ignored) {
            $workers[] = [proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/Support/quote-create-worker.php', (string) $sid, (string) $this->userId, $payload, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            ), $pipes];
        }
        $numbers = [];
        foreach ($workers as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $errors);
            $numbers[] = trim((string) $output);
        }
        sort($numbers);

        self::assertSame(["NAB-{$year}-0003", "NAB-{$year}-0004"], $numbers);
    }

    public function testHistoricVatIsKeptWhenSupplierIsNoLongerVatPayer(): void
    {
        $sid = $this->prepareSupplier();
        $this->db->pdo()->prepare('UPDATE supplier SET is_vat_payer = 0 WHERE id = ?')->execute([$sid]);

        $id = $this->importOne($sid, $this->order(9012, 'CN12', 0));
        $flow = $this->container->get(QuoteWorkflow::class);
        $detail = $flow->detail($sid, $id, true);
        $detail['title'] = 'Změněný název';
        $flow->update($sid, $id, $detail);

        $row = $this->db->pdo()->query("SELECT total_without_vat, total_with_vat FROM sales_quotes WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['total_without_vat' => '1000.00', 'total_with_vat' => '1210.00'], $row);
    }

    public function testNonPayerQuoteGetsNoVatAfterSupplierBecomesPayer(): void
    {
        $sid = $this->prepareSupplier();
        $order = $this->order(9013, 'CN13', 0);
        $order['Items'] = [['Name' => 'Položka', 'Amount' => 1.0, 'VatRate' => 0.0,
            'Prices' => ['TotalWithoutVat' => 1000.0, 'TotalWithVat' => 1000.0]]];

        $id = $this->importOne($sid, $order);

        $row = $this->db->pdo()->query("SELECT total_without_vat, total_with_vat FROM sales_quotes WHERE id = {$id}")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['total_without_vat' => '1000.00', 'total_with_vat' => '1000.00'], $row);
    }

    public function testMismatchedSourceTotalsAreRejectedWithoutQuote(): void
    {
        $sid = $this->prepareSupplier();
        $order = $this->order(9014, 'CN14', 0);
        $order['Items'][0]['Prices']['TotalWithVat'] = 1500.0;

        try {
            $this->importOne($sid, $order);
            self::fail('Nesouhlasící částky musí skončit chybou.');
        } catch (\RuntimeException | \MyInvoice\Service\SalesQuote\QuoteException $e) {
            self::assertStringContainsString('nesouhlasí', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM sales_quotes WHERE supplier_id = {$sid}")->fetchColumn());
    }

    public function testAlreadyInvoicedQuoteCannotBeReopenedOrConvertedAgain(): void
    {
        $sid = $this->prepareSupplier();
        $order = $this->order(9015, 'CN15', 1);
        $order['State'] = 3;
        $id = $this->importOne($sid, $order);
        $flow = $this->container->get(QuoteWorkflow::class);
        $quote = $flow->detail($sid, $id, true);
        self::assertSame('accepted', $quote['status']);
        self::assertTrue($quote['reopen_blocked']);
        self::assertNull($quote['billing']);
        $body = ['idempotency_key' => 'imported-quote'];
        foreach ([
            fn () => $flow->state($sid, $id, $this->userId, ['status' => 'reopen']),
            fn () => $this->container->get(QuoteInvoiceService::class)->convert($sid, $this->userId, $id, $body),
            fn () => $this->container->get(QuoteOrderService::class)->convert($sid, $id, $this->userId, $body),
        ] as $action) {
            try {
                $action();
                self::fail('Vyfakturovanou nabídku nelze znovu použít.');
            } catch (QuoteException $e) {
                self::assertSame('quote_invoiced_idoklad', $e->errorCode);
            }
        }
    }

    public function testStatusFollowsIdokladState(): void
    {
        $status = static fn (int $state, int $sent): array => IdokladImportService::idokladQuoteStatus(['State' => $state, 'PurchaserSentStatus' => $sent]);

        self::assertSame(['draft', false], $status(0, 0));
        self::assertSame(['sent', true], $status(0, 1));
        self::assertSame(['accepted', false], $status(3, 1));
        self::assertSame(['declined', false], $status(4, 0));
    }
}
