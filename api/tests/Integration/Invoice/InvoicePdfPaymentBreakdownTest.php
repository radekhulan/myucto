<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class InvoicePdfPaymentBreakdownTest extends TestCase
{
    use IsolatedSupplierTrait;

    private PDO $pdo;
    private InvoicePdfRenderer $renderer;
    private InvoiceRepository $repo;
    private int $supplier;
    private int $id;
    private ?string $path = null;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $pdo = $container->get(Connection::class)->pdo();
        $this->repo = $container->get(InvoiceRepository::class);
        $this->renderer = $container->get(InvoicePdfRenderer::class);
        $pdo->beginTransaction();
        $this->supplier = $this->createIsolatedSupplier($pdo, 1);
        $pdo->prepare('UPDATE supplier SET embed_isdoc = 0, invoice_pdf_payment_breakdown = 1 WHERE id = ?')
            ->execute([$this->supplier]);
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code, iban)
            VALUES (?, 'CZK', 'CZK', 'Kč', 'Koruna', 'Crown', '1000000005', '0100', 'CZ6501000000001000000005')")
            ->execute([$this->supplier]);
        $currency = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id)
            SELECT ?, 'Test PDF', 'Ulice 1', 'Praha', '11000', id, ? FROM countries WHERE iso2 = 'CZ'")
            ->execute([$this->supplier, $currency]);
        $client = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoices (supplier_id, client_id, currency_id, varsymbol, invoice_type, status,
            issue_date, tax_date, due_date, total_without_vat, total_vat, total_with_vat, supplier_snapshot)
            VALUES (?, ?, ?, '2099000609', 'invoice', 'issued', '2099-01-01', '2099-01-01', '2099-01-14', 10000, 2100, 12100, ?)")
            ->execute([$this->supplier, $client, $currency, '{"invoice_pdf_payment_breakdown":false}']);
        $this->id = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->path && is_file($this->path)) {
            unlink($this->path);
        }
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function add(float $amount, int $day, ?string $vs = null, string $source = 'manual'): void
    {
        $this->pdo->prepare("INSERT INTO invoice_payments
            (supplier_id, invoice_id, amount, paid_on, currency, variable_symbol, source, bank_reference, note)
            VALUES (?, ?, ?, ?, 'CZK', ?, ?, 'PRIVATE-REF', 'PRIVATE-NOTE')")
            ->execute([$this->supplier, $this->id, $amount, sprintf('2099-01-%02d', $day), $vs, $source]);
        $this->pdo->prepare("UPDATE invoices SET paid_total = paid_total + ?, status = IF(paid_total >= amount_to_pay, 'paid', 'issued') WHERE id = ?")
            ->execute([$amount, $this->id]);
    }

    private function html(array $changes = []): string
    {
        return str_replace("\u{00a0}", ' ', $this->renderer->renderHtml($changes + $this->repo->find($this->id), false));
    }

    public function testInstallmentsAndRemainingQr(): void
    {
        self::assertStringNotContainsString('Rozpis úhrad', $this->html());
        $this->add(5000, 5, '000504');
        self::assertStringContainsString('Rozpis úhrad', $this->html());
        $this->add(3000, 2, null, 'settlement');
        $html = $this->html();
        self::assertMatchesRegularExpression('~Uhrazeno.*8 000,00 CZK.*Zbývá uhradit.*4 100,00 CZK.*Rozpis úhrad.*2\. 1\. 2099.*Zápočet.*3 000,00 CZK.*5\. 1\. 2099.*000504.*5 000,00 CZK~s', $html);
        self::assertStringNotContainsString('PRIVATE-', $html);
        $other = $this->createIsolatedSupplier($this->pdo, $this->supplier);
        self::assertStringNotContainsString('Rozpis úhrad', $this->html(['supplier_id' => $other]));
        $invoice = $this->repo->find($this->id);
        $qr = Bootstrap::buildContainer()->get(QrPaymentGenerator::class)->generate(
            'CZK', 4100, '2099000609', $this->renderer->resolveBank($invoice),
            message: QrPaymentGenerator::invoiceMessage('2099000609', 'cs'),
        );
        self::assertNotNull($qr);
        self::assertStringContainsString($qr, $html);
        $retention = $this->html(['retention_amount' => 1000, 'retention_due_date' => '2099-12-31', 'retention_mode' => 'amount']);
        self::assertStringContainsString('Zbývá uhradit nyní', $retention);
        self::assertStringContainsString('3 100,00 CZK', $retention);
        $this->add(4100, 10, null, 'credit_note');
        $paid = $this->html();
        self::assertMatchesRegularExpression('~Rozpis úhrad.*Dobropis.*12 100,00 CZK.*Zbývá uhradit.*0,00 CZK~s', $paid);
        self::assertStringNotContainsString('alt="QR"', $paid);
        $this->add(50, 11);
        self::assertMatchesRegularExpression('~Přeplatek.*50,00 CZK~s', $this->html());
    }

    public function testSingleFullPaymentAndExcludedDocuments(): void
    {
        $this->add(12100, 2);
        self::assertStringNotContainsString('Rozpis úhrad', $this->html());
        self::assertStringNotContainsString('Rozpis úhrad', $this->html(['amount_to_pay' => 12100.03]));
        self::assertStringContainsString('Rozpis úhrad', $this->html(['amount_to_pay' => 12500]));
        $this->add(1, 3);
        foreach ([['status' => 'draft'], ['status' => 'cancelled'], ['invoice_type' => 'credit_note'],
            ['invoice_type' => 'tax_document'], ['paid_total' => 1], ['currency' => 'EUR'], ['amount_to_pay' => -5]] as $changes) {
            self::assertStringNotContainsString('Rozpis úhrad', $this->html($changes));
        }
    }

    public function testProformaAndPaymentCurrency(): void
    {
        $this->add(125.45, 4, 'PRIVATE-901');
        $this->pdo->prepare("UPDATE invoice_payments SET currency = 'EUR' WHERE invoice_id = ?")->execute([$this->id]);
        $html = $this->html(['invoice_type' => 'proforma', 'language' => 'en', 'currency' => 'EUR']);
        self::assertMatchesRegularExpression('~Remaining amount due.*11,974.55 EUR.*Payment breakdown.*Jan 4, 2099.*125.45 EUR~s', $html);
        self::assertStringNotContainsString('PRIVATE-', $html);
        self::assertStringNotContainsString('Variable symbol', substr($html, strpos($html, 'Payment breakdown')));
    }

    public function testLiveSettingAndReconciledVsBypassBothCaches(): void
    {
        $this->add(5000, 3);
        $render = function (): string {
            $this->path = $this->renderer->render($this->id);
            self::assertStringStartsWith('%PDF-', file_get_contents($this->path));
            return hash_file('sha256', $this->path);
        };
        $toggle = $this->pdo->prepare('UPDATE supplier SET invoice_pdf_payment_breakdown = ? WHERE id = ?');
        $toggle->execute([0, $this->supplier]);
        self::assertStringNotContainsString('Rozpis úhrad', $this->html(['supplier_snapshot' => ['invoice_pdf_payment_breakdown' => true]]));
        $original = $render();
        $toggle->execute([1, $this->supplier]);
        $readOnly = $this->renderer->render($this->id, persist: false);
        self::assertNotSame($original, hash_file('sha256', $readOnly));
        $toggle->execute([0, $this->supplier]);
        $readOnlyHash = hash_file('sha256', $readOnly);
        self::assertNotSame($readOnlyHash, $render());
        $toggle->execute([1, $this->supplier]);
        $first = $render();
        self::assertNotSame($original, $first);
        self::assertSame($first, $render());
        $this->pdo->prepare("UPDATE invoice_payments SET variable_symbol = '000901' WHERE invoice_id = ?")->execute([$this->id]);
        $reconciled = $render();
        self::assertNotSame($first, $reconciled);
        $toggle->execute([0, $this->supplier]);
        self::assertNotSame($reconciled, $render());
    }
}
