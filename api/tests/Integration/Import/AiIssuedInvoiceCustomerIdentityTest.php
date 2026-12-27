<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Import;

use MyInvoice\Service\Import\AiIssuedInvoiceExtractor;
use MyInvoice\Service\Import\InvoiceExtractionPrompt;
use MyInvoice\Service\Import\LlmGatewayInterface;
use MyInvoice\Tests\Integration\Stock\StockTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class AiIssuedInvoiceCustomerIdentityTest extends StockTestCase
{
    private const SELLER = ['company_name' => 'Zkušební prodejce s.r.o.', 'ic' => '12345679', 'dic' => 'CZ12345679'];
    private const CONSUMER = ['company_name' => 'Zkušební odběratel', 'ic' => null, 'dic' => null];

    private int $supplierId;
    private int $consumerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplierId = $this->createSupplier();
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE supplier SET company_name = ?, ic = ?, dic = ? WHERE id = ?')
            ->execute([...array_values(self::SELLER), $this->supplierId]);
        $pdo->prepare('INSERT IGNORE INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
            VALUES (?, \'1900-01-01\', 1, 0)')->execute([$this->supplierId]);
        $ownClient = $this->client($this->supplierId, self::SELLER['company_name']);
        $pdo->prepare('UPDATE clients SET ic = ?, dic = ? WHERE id = ?')
            ->execute([self::SELLER['ic'], self::SELLER['dic'], $ownClient]);
        $this->consumerId = $this->client($this->supplierId, self::CONSUMER['company_name']);
    }

    public function testForeignSellerIsRejectedBeforeCreatingDraft(): void
    {
        $other = ['company_name' => 'Další prodejce s.r.o.', 'ic' => '25596641', 'dic' => 'CZ25596641'];
        $out = $this->extract($other, self::CONSUMER);

        self::assertFalse($out['ok']);
        self::assertSame('wrong_tenant', $out['source']);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM invoices WHERE supplier_id = ?');
        $stmt->execute([$this->supplierId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testForeignSellerNameWithoutIdentifiersNeedsReview(): void
    {
        $out = $this->extract(['company_name' => 'Další prodejce s.r.o.'], self::CONSUMER);
        self::assertTrue($out['ok']);
        self::assertStringContainsString('dodavatele', implode(' ', $out['warnings']));
    }

    public function testSwappedConsumerWithoutCompanyIdentifiersIsRestored(): void
    {
        $out = $this->extract(self::CONSUMER, self::SELLER);
        self::assertStringContainsString('prohodil', implode(' ', $out['warnings']));

        self::assertTrue($out['ok'], $out['error'] ?? '');
        self::assertSame($this->consumerId, $out['client_id']);
        $stmt = $this->db->pdo()->prepare('SELECT client_id FROM invoices WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$this->supplierId, $out['invoice_id']]);
        self::assertSame($this->consumerId, (int) $stmt->fetchColumn());
    }

    public function testDuplicateSellerIsRejectedBeforeCreatingDraft(): void
    {
        $out = $this->extract(self::SELLER, ['company_name' => 'Zkušební prodejce']);

        self::assertFalse($out['ok']);
        self::assertSame('no_customer', $out['source']);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM invoices WHERE supplier_id = ?');
        $stmt->execute([$this->supplierId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testCorrectConsumerImportRequestsSellerRole(): void
    {
        $gateway = $this->createMock(LlmGatewayInterface::class);
        $gateway->expects(self::once())->method('extractInvoice')->with($this->supplierId, self::anything(), null, 'vendor')
            ->willReturn(['ok' => true, 'data' => $this->extraction(self::SELLER, self::CONSUMER)]);
        $this->container->set(LlmGatewayInterface::class, $gateway);

        $out = $this->container->get(AiIssuedInvoiceExtractor::class)->extractAndCreate($this->supplierId, $this->userId, "%PDF-1.4\n%%EOF");

        self::assertTrue($out['ok'], $out['error'] ?? '');
        self::assertSame($this->consumerId, $out['client_id']);
        $prompt = InvoiceExtractionPrompt::tenantContext($this->db, $this->supplierId, 'vendor');
        self::assertStringContainsString('VYDANÉ faktury', $prompt);
        self::assertStringContainsString('soukromá osoba', $prompt);
    }

    public function testSeparateBuyerWithSameNameAndDifferentRegistrationIsKept(): void
    {
        $buyer = array_replace(self::SELLER, ['ic' => '25596641', 'dic' => 'CZ25596641']);
        $buyerId = $this->client($this->supplierId, $buyer['company_name']);
        $this->db->pdo()->prepare('UPDATE clients SET ic = ?, dic = ? WHERE id = ?')
            ->execute([$buyer['ic'], $buyer['dic'], $buyerId]);

        $out = $this->extract(self::SELLER, $buyer);

        self::assertTrue($out['ok'], $out['error'] ?? '');
        self::assertSame($buyerId, $out['client_id']);
    }

    public function testSellerCopiedFromContextConflictsWithPrintedSeller(): void
    {
        $pdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir(), 'default_font' => 'dejavusans']);
        $pdf->WriteHTML('Dodavatel: Další prodejce s.r.o.');
        $out = $this->extract(self::SELLER, self::CONSUMER, $pdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));
        self::assertTrue($out['ok']);
        self::assertStringContainsString('dodavatele', implode(' ', $out['warnings']));
    }

    private function extract(array $vendor, array $customer, string $bytes = "%PDF-1.4\n%%EOF"): array
    {
        $gateway = $this->createStub(LlmGatewayInterface::class);
        $gateway->method('extractInvoice')->willReturn(['ok' => true, 'data' => $this->extraction($vendor, $customer)]);
        $this->container->set(LlmGatewayInterface::class, $gateway);

        return $this->container->get(AiIssuedInvoiceExtractor::class)->extractAndCreate($this->supplierId, $this->userId, $bytes);
    }

    private function extraction(array $vendor, array $customer): array
    {
        return [
            'vendor' => $vendor,
            'customer' => $customer,
            'vendor_invoice_number' => '20940031',
            'issue_date' => '2026-11-18',
            'currency' => 'CZK',
            'items' => [['description' => 'Služba', 'quantity' => 1, 'unit_price_without_vat' => 100, 'vat_rate' => 21]],
        ];
    }
}
