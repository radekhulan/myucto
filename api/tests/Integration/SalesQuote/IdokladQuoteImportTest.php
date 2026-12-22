<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\SalesQuote;

use MyInvoice\Service\Import\IdokladImportService;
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
            'PurchaserSentStatus' => $sent, 'State' => 3, 'Description' => 'Syntetická nabídka', 'Note' => 'Poznámka k nabídce',
            'Items' => [
                ['Name' => 'Položka A', 'Amount' => 2.0, 'Unit' => 'ks', 'VatRate' => 21.0,
                 'Prices' => ['TotalWithoutVat' => 1000.0, 'TotalWithVat' => 1210.0]],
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
}
