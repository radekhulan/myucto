<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting\Cash;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\Cash\CashReceiptConversionService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class CashReceiptConversionTest extends TestCase
{
    use IsolatedSupplierTrait;

    #[TestWith([false, 'double_entry', true])]
    #[TestWith([true, 'double_entry', true])]
    #[TestWith([true, 'double_entry', false])]
    #[TestWith([true, 'tax_evidence', true])]
    #[TestWith([true, 'tax_evidence', false])]
    public function testReceiptHasOneExpenseAndOneOriginal(bool $issue, string $mode, bool $payer): void
    {
        $container = Bootstrap::buildContainer();
        $pdo = $container->get(Connection::class)->pdo();
        $source = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $currency = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        $rate = (int) $pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 LIMIT 1')->fetchColumn();
        if (!$source || !$user || !$currency || !$rate) {
            self::markTestSkipped('Chybí testovací firma, uživatel, měna nebo sazba.');
        }
        $remove = [];
        $pdo->beginTransaction();
        try {
            $supplier = $this->createIsolatedSupplier($pdo, $source);
            $pdo->prepare('UPDATE supplier SET accounting_mode = ? WHERE id = ?')->execute([$mode, $supplier]);
            $this->setVatPayerAt($pdo, $supplier, '1900-01-01', $payer);
            $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
            $container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
            $register = $container->get(CashRegisterService::class)->create($supplier, ['name' => 'Pokladna', 'account_code' => '211']);
            $invoice = $this->makeReceipt($pdo, $supplier, $user, $currency, $rate);
            $pdf = "%PDF-1.6\n" . bin2hex(random_bytes(12)) . "\n%%EOF";
            $hash = hash('sha256', $pdf);
            $archive = $container->get(PurchaseInvoicePdfArchiver::class);
            $archive->archiveBytes($invoice, $supplier, $pdf, 'test.pdf');
            $remove[] = $archive->resolveAbsolutePath(PurchaseInvoicePdfArchiver::shardedRelPath($supplier, $hash));
            $remove[] = $container->get(DocumentStorage::class)->pathFor($supplier, $hash, $hash);
            $invoices = $container->get(PurchaseInvoiceRepository::class);
            $service = $container->get(CashReceiptConversionService::class);
            $cash = $container->get(CashDocumentService::class);
            $options = ['cash_register_id' => $register, 'date' => '2099-06-10', 'issue' => $issue];
            self::assertSame(['dimensions' => [], 'expense_account_code' => '518'], $service->preview($supplier, $invoice, $options));
            self::assertSame('draft', $invoices->find($invoice, $supplier)['status']);
            self::assertFileDoesNotExist($remove[1]);

            $cashId = $service->convert($supplier, $invoice, $options, $user);
            $pdo->prepare("INSERT INTO purchase_cash_intake (supplier_id, purchase_invoice_id, cash_document_id, action, created_by)
                VALUES (?, ?, ?, 'receipt', ?)")->execute([$supplier, $invoice, $cashId, $user]);
            self::assertSame('cancelled', $invoices->find($invoice, $supplier)['status']);
            self::assertFalse($invoices->setStatus($invoice, 'received', $supplier));
            self::assertSame($invoice, $invoices->findIdByPdfHash($supplier, $hash, true));
            self::assertNull($invoices->findIdByPdfHash($source, $hash, true));
            $service->attachOriginal($supplier, $invoice, $cashId, $user);
            $docs = $container->get(DocumentRepository::class)->listByEntity($supplier, 'cash_document', $cashId, DocumentViewerContext::companyOnly());
            self::assertSame([$hash], array_column($docs, 'sha256'));
            self::assertSame($pdf, file_get_contents($remove[1]));
            self::assertSame($pdf, file_get_contents($remove[0]));
            try {
                $service->attachOriginal($source, $invoice, $cashId, $user);
                self::fail('Přílohu nelze přenést pod cizí firmou.');
            } catch (CashException $e) {
                self::assertSame(404, $e->httpStatus);
            }

            $doc = $cash->get($supplier, $cashId);
            self::assertSame($payer ? 'vat' : 'none', $doc['vat_mode']);
            self::assertSame('518', $doc['counter_account_code']);
            self::assertSame('purchase', $doc['purpose']);
            self::assertSame($issue ? 'posted' : 'draft', $doc['status']);
            self::assertNull($doc['purchase_invoice_id']);
            $ledger = $container->get(VatLedgerService::class);
            $rows = $ledger->rows($supplier, '2099-06-01', '2099-06-30');
            self::assertSame($issue && $payer ? ['cash'] : [], array_column($rows, 'document_kind'));
            if ($issue && $mode === 'double_entry') {
                $entry = $container->get(JournalEntryRepository::class)->find((int) $doc['journal_entry_id'], $supplier);
                $accounts = $pdo->query("SELECT id, account_code FROM chart_of_accounts WHERE supplier_id = $supplier")->fetchAll(PDO::FETCH_KEY_PAIR);
                $amounts = [];
                foreach ($entry['lines'] as $line) {
                    $amounts[$accounts[$line['account_id']]][$line['side']] = (float) $line['amount'];
                }
                self::assertSame(121.0, $amounts['211']['credit']);
                self::assertSame($payer ? 100.0 : 121.0, $amounts['518']['debit']);
                self::assertSame($payer ? 21.0 : null, $amounts['343.100']['debit'] ?? null);
            } else {
                self::assertNull($doc['journal_entry_id']);
            }

            if ($issue) {
                $cash->reverse($supplier, $cashId, ['reason' => 'Test', 'entry_date' => '2099-06-11'], $user);
                self::assertFalse($invoices->setStatus($invoice, 'received', $supplier));
                self::assertSame([], $ledger->rows($supplier, '2099-06-01', '2099-06-30'));
            } else {
                $cash->deleteDraft($supplier, $cashId);
                self::assertFalse($invoices->hasCashReceipt($supplier, $invoice));
            }
            self::assertNull($invoices->findIdByPdfHash($supplier, $hash, true));
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($remove as $path) {
                if ($path && is_file($path)) unlink($path);
            }
        }
    }

    /**
     * Účtenka vázaná v rozpracované dohodě o zápočtu: převod by ji stornoval a dohoda by započetla neplatný doklad.
     * Nabídka dohody koncept účtenky neobsahuje, vazba je proto vložená přímo.
     */
    public function testReceiptInDraftOffsetAgreementIsNotConverted(): void
    {
        $container = Bootstrap::buildContainer();
        $pdo = $container->get(Connection::class)->pdo();
        $source = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $user = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $currency = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' LIMIT 1")->fetchColumn();
        $rate = (int) $pdo->query('SELECT id FROM vat_rates WHERE rate_percent = 21 LIMIT 1')->fetchColumn();
        if (!$source || !$user || !$currency || !$rate) {
            self::markTestSkipped('Chybí testovací firma, uživatel, měna nebo sazba.');
        }
        $pdo->beginTransaction();
        try {
            $supplier = $this->createIsolatedSupplier($pdo, $source);
            $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$supplier]);
            $this->setVatPayerAt($pdo, $supplier, '1900-01-01', true);
            $container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier);
            $container->get(AccountingPeriodRepository::class)->create($supplier, 2099, '2099-01-01', '2099-12-31');
            $register = $container->get(CashRegisterService::class)->create($supplier, ['name' => 'Pokladna', 'account_code' => '211']);
            $receipt = $this->makeReceipt($pdo, $supplier, $user, $currency, $rate);
            $service = $container->get(CashReceiptConversionService::class);
            $options = ['cash_register_id' => $register, 'date' => '2099-06-10', 'issue' => true];
            self::assertSame('518', $service->preview($supplier, $receipt, $options)['expense_account_code'], 'Předpoklad: bez dohody převod projde.');

            $pdo->prepare("INSERT INTO offset_agreements (supplier_id, partner_id, agreement_date, document_no, total_amount)
                SELECT supplier_id, vendor_id, '2099-06-10', 'ZAP-2099-0001', 121 FROM purchase_invoices WHERE id = ?")->execute([$receipt]);
            $pdo->prepare("INSERT INTO offset_agreement_items (agreement_id, supplier_id, doc_type, doc_id, amount)
                VALUES (?, ?, 'purchase_invoice', ?, 121)")->execute([(int) $pdo->lastInsertId(), $supplier, $receipt]);
            try {
                $service->convert($supplier, $receipt, $options, $user);
                self::fail('Účtenku v dohodě o zápočtu nelze převést.');
            } catch (CashException $e) {
                self::assertSame('receipt_payment_link', $e->errorCode);
            }
            self::assertSame('draft', $container->get(PurchaseInvoiceRepository::class)->find($receipt, $supplier)['status']);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function makeReceipt(PDO $pdo, int $supplier, int $user, int $currency, int $rate): int
    {
        $pdo->prepare("INSERT INTO clients
            (supplier_id, company_name, street, city, zip, country_id, dic, main_email, language, currency_default_id, is_customer, is_vendor)
            VALUES (?, 'Servis', 'Test 1', 'Praha', '11000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1),
                'CZ12345678', 'test@example.com', 'cs', ?, 0, 1)")->execute([$supplier, $currency]);
        $vendor = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO purchase_invoices
            (supplier_id, vendor_id, vendor_invoice_number, document_kind, issue_date, tax_date, due_date, received_at,
             currency_id, vendor_snapshot, vendor_is_vat_payer, total_without_vat, total_vat, total_with_vat,
             status, vat_classification_code, payment_method, created_by)
            VALUES (?, ?, 'RX123', 'receipt', '2099-06-10', '2099-06-10', '2099-06-10', '2099-06-10',
                ?, '{}', 1, 100, 21, 121, 'draft', '40', 'cash', ?)")->execute([$supplier, $vendor, $currency, $user]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO purchase_invoice_items
            (purchase_invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
             total_without_vat, total_vat, total_with_vat, expense_account_code)
            VALUES (?, 'Servis', 1, 100, ?, 21, 100, 21, 121, '518')")->execute([$id, $rate]);
        return $id;
    }
}
