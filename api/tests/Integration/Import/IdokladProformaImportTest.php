<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\IdokladBankTransactionImporter;
use PHPUnit\Framework\Attributes\Group;

/** Proformy, prodejky, částečné úhrady, identita dokladu a hranice synchronizace. Syntetická data. */
#[Group('integration')]
final class IdokladProformaImportTest extends IdokladImportTestCase
{
    private const ALL_SALES = ['include_issued' => true, 'include_proformas' => true, 'include_sales_receipts' => true, 'include_quotes' => false];
    private const OFF = ['include_proformas' => false, 'include_sales_receipts' => false, 'include_quotes' => false];

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $pdo = $this->db->pdo();
            foreach ($this->supplierIds as $sid) {
                $pdo->prepare("DELETE t FROM bank_transactions t JOIN bank_statements s ON s.id = t.statement_id WHERE s.supplier_id = ?")->execute([$sid]);
                $pdo->prepare('DELETE FROM bank_statements WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM external_bank_account_mappings WHERE supplier_id = ?')->execute([$sid]);
                $pdo->prepare('DELETE FROM accounting_supplier_settings WHERE supplier_id = ?')->execute([$sid]);
            }
        }
        parent::tearDown();
    }

    /** @return array<string,mixed> doklad na 10 000 Kč s DPH */
    private static function tenThousand(int $id, string $number, int $status, float $paid = 0.0, array $over = []): array
    {
        $items = [self::line('Služba', 1.0, 10000.0, 0.0)];
        $doc = self::document($id, $number, $items, $over + ['PaymentStatus' => $status, 'DateOfPayment' => '2026-03-10']);
        $doc['Prices'] = ['TotalPaid' => $paid];
        return $doc;
    }

    private function partnerB(): int
    {
        $clientId = $this->client($this->supplierId, 'Druhý odběratel');
        $this->db->pdo()->prepare('UPDATE clients SET idoklad_id = 777002 WHERE id = ?')->execute([$clientId]);
        return $clientId;
    }

    private static function pdf(string $label): string
    {
        return base64_encode('%PDF-1.4 ' . $label);
    }

    private function withBankAccount(): void
    {
        $this->db->pdo()->prepare("UPDATE currencies SET account_number = ?, bank_code = '0100' WHERE id = ?")
            ->execute([(string) (1000000000 + $this->supplierId), $this->currencyIdFor($this->supplierId)]);
        $this->db->pdo()->prepare(
            "INSERT INTO external_bank_account_mappings (supplier_id, provider, external_account_id, currency_id, sync_status)
             VALUES (?, 'idoklad', '5', ?, 'matched')"
        )->execute([$this->supplierId, $this->currencyIdFor($this->supplierId)]);
    }

    /** @return array<string,mixed> */
    private static function movement(int $id, float $amount, int $documentId, int $documentType = 0, string $date = '2026-03-10'): array
    {
        return [
            'Id' => $id, 'BankAccountId' => 5, 'DateOfTransaction' => $date, 'MovementType' => 1,
            'Prices' => ['TotalWithVat' => $amount],
            'PairedDocument' => ['DocumentId' => $documentId, 'DocumentType' => $documentType],
        ];
    }

    private function importBank(): void
    {
        $this->container->get(IdokladBankTransactionImporter::class)->import($this->supplierId, false);
    }

    /** @return array{0:float,1:int} zbývá k úhradě a počet plateb */
    private function outstanding(int $invoiceId): array
    {
        $pdo = $this->db->pdo();
        $rest = (float) $pdo->query("SELECT amount_to_pay - paid_total FROM invoices WHERE id = {$invoiceId}")->fetchColumn();
        $count = (int) $pdo->query("SELECT COUNT(*) FROM invoice_payments WHERE invoice_id = {$invoiceId}")->fetchColumn();
        return [$rest, $count];
    }

    public function testProformaAndInvoiceWithSameIdKeepOwnCustomerAndPdf(): void
    {
        $other = $this->partnerB();
        $this->api['IssuedInvoices'] = [self::tenThousand(7, 'FV1', 0)];
        $this->api['ProformaInvoices'] = [self::tenThousand(7, 'ZF1', 0, 0.0, ['PartnerId' => 777002])];
        $this->api['IssuedInvoices/7/GetPdf'] = [];
        $this->api['ProformaInvoices/7/GetPdf'] = [];

        $this->runImport(self::ALL_SALES + ['download_attachments' => true]);

        $invoices = array_column($this->rows('invoices'), null, 'invoice_type');
        self::assertSame($this->clientId, (int) $invoices['invoice']['client_id']);
        self::assertSame($other, (int) $invoices['proforma']['client_id']);
        self::assertContains('IssuedInvoices/7/GetPdf', $this->requests);
        self::assertContains('ProformaInvoices/7/GetPdf', $this->requests);
        self::assertSame(2, count(array_filter($this->requests, static fn (string $p): bool => str_ends_with($p, '/GetPdf'))));
    }

    public function testCreditNotePdfIsNotAttachedFromAnUncertainSource(): void
    {
        $this->api['CreditNotes'] = [self::document(7, 'D1', [self::line('Vratka', -1.0, -100.0)])];

        $log = $this->runImport(self::OFF + ['include_issued' => true, 'download_attachments' => true]);

        self::assertStringContainsString('PDF dobropisu se nepřikládá', $log);
        self::assertSame([], array_filter($this->requests, static fn (string $p): bool => str_ends_with($p, '/GetPdf')));
    }

    public function testBankMovementPairsByDocumentKindAndId(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(7, 'FV1', 0)];
        $this->api['ProformaInvoices'] = [self::tenThousand(7, 'ZF1', 0)];
        $this->runImport(self::ALL_SALES);
        $invoices = array_column($this->rows('invoices'), 'id', 'invoice_type');

        $this->api['BankStatements'] = [self::movement(1, 3000.0, 7, 1, '2027-01-05')];
        $this->importBank();

        self::assertSame([7000.0, 1], $this->outstanding((int) $invoices['proforma']));
        self::assertSame([10000.0, 0], $this->outstanding((int) $invoices['invoice']));
    }

    public function testPartialPaymentLeavesRestAndIsNotCountedTwice(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(8, 'FV2', 2, 6000.0)];

        $this->runImport(self::OFF + ['include_issued' => true]);
        $this->runImport(self::OFF + ['include_issued' => true]);

        [$invoice] = $this->rows('invoices');
        $id = (int) $invoice['id'];
        self::assertSame('issued', $invoice['status']);
        self::assertSame([4000.0, 1], $this->outstanding($id), 'bez banky, i po opakovaném importu');

        // Pohyby, které už jsou v uhrazených 6 000 Kč (dvě splátky), částku nezvýší.
        $this->api['BankStatements'] = [self::movement(1, 2000.0, 8), self::movement(2, 4000.0, 8)];
        $this->importBank();
        $this->importBank();
        self::assertSame([4000.0, 2], $this->outstanding($id), 's bankou');

        // Pozdější platba po importu je nová.
        $this->api['BankStatements'] = [self::movement(3, 4000.0, 8, 0, date('Y-m-d', strtotime('+1 day')))];
        $this->importBank();
        self::assertSame([0.0, 3], $this->outstanding($id));
    }

    public function testPartialPaymentOnImportDayWithoutPaymentDateIsCountedOnce(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(8, 'FV2', 2, 6000.0, ['DateOfPayment' => null])];
        $this->runImport(self::OFF + ['include_issued' => true]);
        $this->api['BankStatements'] = [self::movement(1, 6000.0, 8, 0, date('Y-m-d'))];
        $this->importBank();
        self::assertSame([4000.0, 1], $this->outstanding((int) $this->rows('invoices')[0]['id']));
    }

    public function testExplicitLinkNeverFallsBackToAnotherInvoiceBySymbol(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(7, '12345', 0)];
        $this->runImport(self::OFF + ['include_issued' => true]);
        $invalid = self::movement(1, 10000.0, 7);
        $invalid['PairedDocument']['DocumentType'] = 'other';
        $this->api['BankStatements'] = [
            $invalid + ['VariableSymbol' => '12345'],
            self::movement(2, 10000.0, 7, 1) + ['VariableSymbol' => '12345'],
        ];
        $this->importBank();
        self::assertSame([10000.0, 0], $this->outstanding((int) $this->rows('invoices')[0]['id']));
    }

    public function testHistoricalBankMovementBySymbolDoesNotDoubleImportedPartialPayment(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(7, '12345', 2, 5000.0)];
        $this->runImport(self::OFF + ['include_issued' => true]);
        $invoiceId = (int) $this->rows('invoices')[0]['id'];
        $payment = self::movement(1, 5000.0, 7) + ['VariableSymbol' => '12345'];
        unset($payment['PairedDocument']);
        $this->api['BankStatements'] = [$payment];
        $this->importBank();
        self::assertSame([5000.0, 1], $this->outstanding($invoiceId));
        $reason = $this->db->pdo()->prepare('SELECT match_reason FROM bank_transactions t JOIN bank_statements s ON s.id = t.statement_id WHERE s.supplier_id = ?');
        $reason->execute([$this->supplierId]);
        self::assertSame('idoklad_partial_verify', $reason->fetchColumn());

        $payment['Id'] = 2;
        $payment['DateOfTransaction'] = date('Y-m-d', strtotime('+1 day'));
        $this->api['BankStatements'] = [$payment];
        $this->importBank();
        self::assertSame([0.0, 2], $this->outstanding($invoiceId));
    }

    public function testExplicitMovementLargerThanHistoricalPartialIsLeftForReview(): void
    {
        $this->withBankAccount();
        $this->api['IssuedInvoices'] = [self::tenThousand(7, '12345', 2, 4000.0)];
        $this->runImport(self::OFF + ['include_issued' => true]);
        $this->api['BankStatements'] = [self::movement(1, 6000.0, 7)];
        $this->importBank();
        self::assertSame([6000.0, 1], $this->outstanding((int) $this->rows('invoices')[0]['id']));
    }

    public function testDryRunShowsOutcomesAndNeitherDryRunNorFailureMovesBookmark(): void
    {
        $this->api['IssuedInvoices'] = [
            self::tenThousand(1, 'FV1', 0), self::tenThousand(2, 'FV2', 2, 6000.0), self::tenThousand(3, 'FV3', 1),
        ];
        $bookmark = fn () => $this->db->pdo()->query("SELECT idoklad_last_imported_at FROM supplier WHERE id = {$this->supplierId}")->fetchColumn();

        $log = $this->runImport(self::OFF + ['include_issued' => true, 'dry_run' => true]);
        self::assertStringContainsString('rovnou se vystaví 2 (z toho částečně uhrazených 1), jako zaplacené 1, koncept 0', $log);
        self::assertSame([], $this->rows('invoices'));
        self::assertNull($bookmark());

        $this->api['IssuedInvoices'][] = self::tenThousand(4, 'FV4', 0, 0.0, ['PartnerId' => 999999]);
        $this->runImport(self::OFF + ['include_issued' => true]);
        self::assertNull($bookmark());

        array_pop($this->api['IssuedInvoices']);
        $this->runImport(self::OFF + ['include_issued' => true]);
        self::assertNull($bookmark());
        $this->runImport(['include_quotes' => true]);
        self::assertNull($bookmark());
        $all = ['include_clients' => true, 'include_issued' => true, 'include_received' => true, 'include_receipts' => true];
        $this->runImport($all + ['dry_run' => true]);
        self::assertNull($bookmark());
        $this->runImport($all);
        self::assertNotNull($bookmark());
    }

    public function testFirstImportOfNewKindsIgnoresEarlierBookmark(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET idoklad_last_imported_at = NOW() WHERE id = ?')->execute([$this->supplierId]);
        $this->api['ProformaInvoices'] = [self::tenThousand(1, 'ZF1', 0)];
        $this->api['SalesReceipts'] = [self::tenThousand(2, 'PD1', 1)];

        $this->runImport(self::ALL_SALES + ['incremental' => true]);

        self::assertCount(2, $this->rows('invoices'));
    }

    public function testDocumentsInLockedPeriodStayDraft(): void
    {
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, "2026-03-31")')
            ->execute([$this->supplierId]);
        $this->api['IssuedInvoices'] = [self::tenThousand(1, 'FV1', 0)];
        $this->api['SalesReceipts'] = [self::tenThousand(2, 'PD1', 1)];

        $log = $this->runImport(self::ALL_SALES);

        self::assertSame(['draft', 'draft'], array_column($this->rows('invoices'), 'status'));
        self::assertStringContainsString('uzamčeného období', $log);
    }

    public function testFailureBetweenCreationAndPaymentLeavesNothingBehind(): void
    {
        $this->api['IssuedInvoices'] = [self::tenThousand(1, 'FV1', 2, 6000.0)];
        $pdo = $this->db->pdo();
        $pdo->exec('DROP TRIGGER IF EXISTS test_idoklad_payment_fail');
        $pdo->exec("CREATE TRIGGER test_idoklad_payment_fail BEFORE INSERT ON invoice_payments FOR EACH ROW
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'syntetické přerušení'");
        try {
            $log = $this->runImport(self::OFF + ['include_issued' => true]);
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS test_idoklad_payment_fail');
        }

        self::assertStringContainsString('syntetické přerušení', $log);
        self::assertSame([], $this->rows('invoices'));

        $this->runImport(self::OFF + ['include_issued' => true]);
        [$invoice] = $this->rows('invoices');
        self::assertSame([4000.0, 1], $this->outstanding((int) $invoice['id']));
    }

    public function testSameNumberAcrossSeriesGetsSuffixAndKeepsPaymentSymbol(): void
    {
        $this->api['IssuedInvoices'] = [self::tenThousand(1, '20260001', 0)];
        $this->api['ProformaInvoices'] = [self::tenThousand(1, '20260001', 0)];

        $this->runImport(self::ALL_SALES);

        $invoices = array_column($this->rows('invoices'), null, 'invoice_type');
        self::assertSame('20260001', $invoices['invoice']['varsymbol']);
        self::assertSame('20260001-ZAL', $invoices['proforma']['varsymbol']);
        self::assertSame('20260001', $invoices['proforma']['payment_variable_symbol']);
    }

    public function testIssuedInvoicePdfComesFromItsOwnEndpointEvenWhenTypedAsProforma(): void
    {
        $this->api['IssuedInvoices'] = [self::tenThousand(15, 'FV15', 0, 0.0, ['DocumentType' => 1])];
        $this->api['IssuedInvoices/15/GetPdf'] = [];

        $this->runImport(self::OFF + ['include_issued' => true, 'download_attachments' => true]);

        self::assertContains('IssuedInvoices/15/GetPdf', $this->requests);
        self::assertNotContains('ProformaInvoices/15/GetPdf', $this->requests);
    }
    public function testSalesReceiptDistinguishesCardFromCash(): void
    {
        $this->api['PaymentOptions'] = [['Id' => 1, 'Name' => 'Hotově'], ['Id' => 2, 'Name' => 'Platební kartou']];
        $this->api['SalesReceipts'] = [
            self::tenThousand(1, 'PD1', 1, 0.0, ['Payments' => [['PaymentOptionId' => 2]]]),
            self::tenThousand(2, 'PD2', 1, 0.0, ['Payments' => [['PaymentOptionId' => 1]], 'PartnerId' => 0]),
        ];

        $this->runImport(self::ALL_SALES);

        self::assertSame(['card', 'cash'], array_column($this->rows('invoices'), 'payment_method'));
        self::assertSame(['paid', 'paid'], array_column($this->rows('invoices'), 'status'));
    }
}
