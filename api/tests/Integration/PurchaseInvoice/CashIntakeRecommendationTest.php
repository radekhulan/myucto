<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\PurchaseInvoice;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentExtractionRepository;
use MyInvoice\Service\Document\ScanAttach\ScanExtractionNormalizer;
use MyInvoice\Service\Import\AiPdfExtractor;
use MyInvoice\Service\Import\ClientResolver;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;
use MyInvoice\Service\PurchaseInvoice\CashIntakeRecommendationService;
use MyInvoice\Tests\Support\FakeLlmGateway;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class CashIntakeRecommendationTest extends TestCase
{
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $vendor;
    private int $register;
    private string $ic;
    private CashIntakeRecommendationService $service;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('Vyžaduje testovací databázi.');
        }
        $this->db = Bootstrap::buildContainer()->get(Connection::class);
        $this->service = new CashIntakeRecommendationService($this->db);
        $this->pdo = $this->db->pdo();
        $this->supplier = (int) $this->pdo->query('SELECT MIN(id) FROM supplier WHERE is_vat_payer=1 AND ic IS NOT NULL')->fetchColumn();
        if (!$this->supplier) {
            self::markTestSkipped('Vyžaduje firmu s IČO a plátcovstvím DPH.');
        }
        $this->pdo->beginTransaction();
        $this->ic = (string) random_int(10000000, 99999999);
        $this->pdo->prepare(
            "INSERT INTO clients (supplier_id,company_name,ic,street,city,zip,country_id,currency_default_id)
             VALUES (?, 'Test pokladna', ?, '', '', '', (SELECT id FROM countries WHERE iso2='CZ' LIMIT 1),
                     (SELECT id FROM currencies WHERE code='CZK' AND supplier_id=$this->supplier LIMIT 1))"
        )->execute([$this->supplier, $this->ic]);
        $this->vendor = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO cash_registers (supplier_id,name) VALUES (?,?)")
            ->execute([$this->supplier, 'Test ' . $this->ic]);
        $this->register = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function invoice(string $number, int $sequence = 0): int
    {
        $this->pdo->prepare(
            "INSERT INTO purchase_invoices
               (supplier_id,vendor_id,vendor_invoice_number,vendor_number_seq,document_kind,issue_date,due_date,received_at,
                currency_id,vendor_snapshot,created_by,total_with_vat,payment_method,payment_method_source,pdf_path,pdf_hash,
                extraction_warning,extraction_review)
             VALUES (?,?,?,?,'receipt','2026-03-10','2026-03-10','2026-03-10',
                     (SELECT id FROM currencies WHERE code='CZK' AND supplier_id=$this->supplier LIMIT 1),'{}',(SELECT MIN(id) FROM users),121,'cash','ai',
                     'test.pdf',?,?,?)"
        )->execute([$this->supplier, $this->vendor, $number, $sequence, $this->hash($number . $sequence),
            AiPdfExtractor::PAID_PER_DOCUMENT_WARNING, '{"paid_per_document":true}']);
        return (int) $this->pdo->lastInsertId();
    }

    private function hash(string $key): string
    {
        return hash('sha256', $this->ic . $key);
    }

    private function record(string $number, array $override = []): void
    {
        $data = array_replace_recursive([
            'issue_date' => '2026-03-10', 'total_with_vat' => 121.0, 'currency' => 'CZK', 'vendor' => ['ic' => $this->ic],
            'vendor_invoice_number' => $number, 'document_kind' => 'receipt', 'already_paid' => true,
            'payment' => ['method' => 'cash', 'method_confidence' => 0.99, 'settlement' => 'cash_paid'],
        ], $override);
        (new DocumentExtractionRepository($this->db))->save(
            $this->supplier, null, $this->hash($number . '0'), ScanExtractionNormalizer::SCHEMA_VERSION,
            'ok', ScanExtractionNormalizer::normalize($data), $data, 'fixture', null, null,
        );
    }

    private function cash(): int
    {
        $this->pdo->prepare(
            "INSERT INTO cash_documents (supplier_id,register_id,doc_type,purpose,issue_date,partner_ic,description,total_amount)
             VALUES (?,?,'out','purchase','2026-03-10',?,'Test pokladny',121)"
        )->execute([$this->supplier, $this->register, $this->ic]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testFullPdfImportPreservesSettlementEvidence(): void
    {
        $container = Bootstrap::buildContainer();
        $container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplier);
        $user = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $own = $this->pdo->query("SELECT ic FROM supplier WHERE id=$this->supplier")->fetchColumn();
        $batch = bin2hex(random_bytes(12));
        $pdf = "%PDF-1.4\n% SYNTHETIC-CASH-$batch\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $date = date('Y-m-d');
        $this->pdo->exec("INSERT INTO chart_of_accounts (supplier_id,account_code,name,account_type)
            VALUES ($this->supplier,'501.997','Materiál','expense') ON DUPLICATE KEY UPDATE is_active=1");
        $this->pdo->exec("INSERT INTO expense_classification_rules
            (supplier_id,name,vendor_client_id,expense_kind,target_account_code,application_mode)
            VALUES ($this->supplier,'Test materiál',$this->vendor,'material','501.997','auto')");
        $llm = new FakeLlmGateway(fn (): array => [
            'vendor' => ['company_name' => 'Test pokladna', 'ic' => $this->ic, 'is_vat_payer' => true],
            'customer' => ['company_name' => 'Odběratel', 'ic' => $own],
            'issue_date' => $date, 'tax_date' => $date, 'due_date' => $date,
            'vendor_invoice_number' => 'R-' . $batch, 'document_kind' => 'receipt',
            'total_without_vat' => 100.0, 'total_with_vat' => 121.0, 'currency' => 'CZK', 'already_paid' => true,
            'unit_prices_include_vat' => true, 'unit_prices_stated' => true,
            'payment' => ['method' => 'cash', 'method_confidence' => 1.0, 'settlement' => 'cash_paid'],
            'items' => [['description' => 'Šroub M8', 'quantity' => 1, 'unit' => 'ks',
                'unit_price_without_vat' => 121, 'vat_rate' => 21, 'expense_kind' => 'material', 'expense_kind_confidence' => 1.0]],
        ]);
        $resolver = $this->createStub(ClientResolver::class);
        $resolver->method('resolveVendor')->willReturn(['id' => $this->vendor, 'created' => false, 'role_added' => false, 'is_vat_payer' => true]);
        $extractor = $container->make(AiPdfExtractor::class, ['anthropic' => $llm, 'clientResolver' => $resolver]);
        $file = $container->get(PurchaseInvoicePdfArchiver::class)->archiveRoot() . '/'
            . PurchaseInvoicePdfArchiver::shardedRelPath($this->supplier, hash('sha256', $pdf));
        try {
            $result = $extractor->extractAndCreate($this->supplier, $user, $pdf, null, 'uctenka.pdf', $batch, true);
            self::assertTrue($result['ok'], $result['error'] ?? '');
            $id = (int) $result['purchase_invoice_id'];
            $row = $this->pdo->query("SELECT import_batch_id,status,extraction_warning,extraction_review,payment_method_source,
                payment_method,total_with_vat FROM purchase_invoices WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
            self::assertSame($batch, $row['import_batch_id']);
            self::assertSame('draft', $row['status']);
            $suggestion = $this->service->recommend($this->supplier, $id);
            self::assertSame('cash_receipt', $suggestion['kind']);
            self::assertTrue($suggestion['auto_eligible'], json_encode($row, JSON_UNESCAPED_UNICODE));
            self::assertSame('501.997', $suggestion['expense_account_code']);
            self::assertFileExists($file);
            $settings = $container->get(\MyInvoice\Service\PurchaseInvoice\CashIntakeSettings::class);
            $service = $container->get(\MyInvoice\Service\PurchaseInvoice\CashIntakeService::class);
            $request = ['invoice_id' => $id, 'action' => 'suggest', 'issue' => true];
            self::assertSame('keep', $service->preview($this->supplier, $request, true)['action']);
            $settings->save($this->supplier, $user, [
                'mode' => 'auto', 'cash_register_id' => $this->register, 'auto_issue' => true,
                'settle_invoices' => false, 'suggest_dimensions' => true, 'suggest_accounts' => true,
            ]);
            self::assertNotNull($service->preview($this->supplier, $request, false)['blocked']);
            $preview = $service->preview($this->supplier, $request, true);
            self::assertNull($preview['blocked']);
            self::assertTrue($preview['auto_ready'], json_encode($preview, JSON_UNESCAPED_UNICODE));
            $request += ['token' => $preview['token'], 'automatic' => true];
            $posted = $service->process($this->supplier, $user, $request, true);
            self::assertSame('issued', $posted['status']);
            self::assertSame('already_done', $service->process($this->supplier, $user, $request, true)['status']);
        } finally {
            $hash = hash('sha256', $pdf);
            $stored = $container->get(\MyInvoice\Service\Document\DocumentStorage::class)->pathFor($this->supplier, $hash, $hash);
            if (is_file($stored)) unlink($stored);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testExplicitEvidenceRequiredForAutomaticProcessing(): void
    {
        $expected = [];
        foreach ([
            ['cash_receipt', true, []],
            ['cash_receipt', false, ['payment' => ['settlement' => null]]],
            ['unknown', false, ['already_paid' => false]],
            ['unknown', false, ['payment' => ['method_confidence' => 0.1]]],
            ['unknown', false, ['payment' => ['method' => 'cash_on_delivery']]],
            ['unknown', false, ['payment' => ['settlement' => 'mixed']]],
            ['unknown', false, ['payment' => ['settlement' => 'atm']]],
            ['employee', false, ['payment' => ['settlement' => 'employee']]],
            ['card', false, ['card_last4' => '1234']],
            ['card', false, ['payment' => ['method' => 'card']]],
            ['bank', false, ['payment' => ['method' => 'direct_debit']]],
            ['refund', false, ['document_kind' => 'credit_note']],
            ['cash_receipt', false, ['payment' => ['method_confidence' => 0.90]]],
            ['cash_receipt', false, ['total_with_vat' => 120]],
            ['cash_receipt', false, ['issue_date' => '2026-03-11']],
            ['cash_receipt', false, ['vendor' => ['ic' => '123']]],
            ['cash_receipt', false, ['company_role' => 'vendor']],
            ['cash_receipt', false, ['currency' => 'USD']],
            ['cash_receipt', false, ['advance_reference' => 'ABC']],
        ] as $i => [$kind, $auto, $override]) {
            $number = 'R' . $i;
            $expected[$this->invoice($number)] = [$kind, $auto];
            $this->record($number, $override);
        }
        $batch = $this->service->recommendMany($this->supplier, array_keys($expected));
        self::assertCount(count($expected), $batch);
        foreach ($expected as $id => $flags) {
            self::assertSame($flags, [$batch[$id]['kind'], $batch[$id]['auto_eligible']], 'ID ' . $id);
            self::assertFalse($batch[$id]['duplicate']);
            self::assertTrue($batch[$id]['has_original']);
        }
        $firstId = array_key_first($expected);
        $this->pdo->exec("UPDATE purchase_invoices SET extraction_warning = 'Nesouhlasí DPH' WHERE id = $firstId");
        self::assertFalse($this->service->recommend($this->supplier, $firstId)['auto_eligible']);
        self::assertSame([], $this->service->recommend($this->supplier + 1, $firstId));
        self::assertSame([], $this->service->recommendMany($this->supplier, []));
    }

    public function testManualPaymentAndVendorDefaultsAreDifferent(): void
    {
        $id = $this->invoice('R1');
        $this->pdo->exec("UPDATE purchase_invoices SET pdf_path = NULL,pdf_hash = NULL,
            payment_method_source = 'vendor',document_kind='invoice',status='received' WHERE id=$id");
        self::assertSame('unknown', $this->service->recommend($this->supplier, $id)['kind']);
        $this->pdo->exec("UPDATE purchase_invoices SET payment_method_source = 'manual' WHERE id=$id");
        $result = $this->service->recommend($this->supplier, $id);
        self::assertSame('cash_invoice', $result['kind']);
        self::assertFalse($result['auto_eligible']);
        self::assertFalse($result['has_original']);
        $this->pdo->exec("UPDATE purchase_invoices SET note_above_items = 'Výběr hotovosti z bankomatu' WHERE id=$id");
        self::assertSame('unknown', $this->service->recommend($this->supplier, $id)['kind']);
        self::assertTrue($this->service->recommend($this->supplier, $id)['hard_block']);
        $this->pdo->exec("UPDATE purchase_invoices SET note_above_items = NULL,pdf_path='r.pdf' WHERE id=$id");
        self::assertTrue($this->service->recommend($this->supplier, $id)['has_original']);
        $this->pdo->prepare("UPDATE purchase_invoices SET pdf_hash=? WHERE id=$id")->execute([$this->hash('R10')]);
        $this->record('R1', ['payment' => ['method' => 'card', 'settlement' => null]]);
        self::assertSame('cash_invoice', $this->service->recommend($this->supplier, $id)['kind']);
        $this->pdo->exec("UPDATE purchase_invoices SET card_last4='6789' WHERE id=$id");
        self::assertSame('card', $this->service->recommend($this->supplier, $id)['kind']);
        $this->pdo->exec("UPDATE purchase_invoices SET card_last4=NULL,payment_ordered_at=NOW() WHERE id=$id");
        self::assertSame('bank', $this->service->recommend($this->supplier, $id)['kind']);
    }

    public function testReimportAfterConversionChecksActiveCashDocument(): void
    {
        $original = $this->invoice('R1');
        $copy = $this->invoice('R1', 1);
        $other = $this->invoice('R2');
        $this->pdo->exec("UPDATE purchase_invoices SET pdf_hash = (SELECT pdf_hash FROM purchase_invoices WHERE id=$original) WHERE id=$other");
        self::assertTrue($this->service->recommend($this->supplier, $copy)['duplicate']);
        self::assertTrue($this->service->recommend($this->supplier, $other)['duplicate']);
        $this->pdo->exec("UPDATE purchase_invoices SET status='cancelled' WHERE id=$original");
        self::assertFalse($this->service->recommend($this->supplier, $copy)['duplicate']);
        $cash = $this->cash();
        $this->pdo->exec("INSERT INTO purchase_cash_intake (supplier_id,purchase_invoice_id,cash_document_id,action,created_by)
            VALUES ($this->supplier,$original,$cash,'receipt',(SELECT MIN(id) FROM users))");
        foreach ([$copy, $other] as $id) {
            self::assertTrue($this->service->recommend($this->supplier, $id)['duplicate']);
        }
        $this->pdo->exec("UPDATE cash_documents SET status='reversed' WHERE id=$cash");
        foreach ([$copy, $other] as $id) {
            self::assertFalse($this->service->recommend($this->supplier, $id)['duplicate']);
        }
    }

    public function testMatchedCashAmountAloneIsNotConclusiveButScanIs(): void
    {
        $id = $this->invoice('R1');
        $this->record('R1');
        $cash = $this->cash();
        $result = $this->service->recommend($this->supplier, $id);
        self::assertFalse($result['duplicate']);
        self::assertFalse($result['auto_eligible']);
        self::assertStringContainsString('pokladně', $result['reason']);
        $this->pdo->prepare("INSERT INTO documents (supplier_id,title,original_name,filename,sha256,mime_type,size_bytes)
            VALUES (?,'Test','r.pdf','r.pdf',?,'application/pdf',42)")->execute([$this->supplier, $this->hash('R10')]);
        $document = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO document_links (supplier_id,document_id,entity_type,entity_id)
            VALUES ($this->supplier,$document,'cash_document',$cash)");
        self::assertTrue($this->service->recommend($this->supplier, $id)['duplicate']);
        $this->pdo->exec("UPDATE documents SET deleted_at=NOW() WHERE id=$document");
        self::assertFalse($this->service->recommend($this->supplier, $id)['duplicate']);
        $this->pdo->exec("UPDATE cash_documents SET external_barcode='BC-$this->ic' WHERE id=$cash");
        $this->pdo->exec("UPDATE purchase_invoices SET external_barcode='BC-$this->ic' WHERE id=$id");
        self::assertTrue($this->service->recommend($this->supplier, $id)['duplicate']);
    }

    public function testHistoryOnlySuggestsActiveAccountsAndVisibleDimensions(): void
    {
        $id = $this->invoice('R1');
        $cash = $this->cash();
        $this->pdo->exec("INSERT INTO chart_of_accounts (supplier_id,account_code,name,account_type)
            VALUES ($this->supplier,'501.997','Materiál','expense') ON DUPLICATE KEY UPDATE is_active=1");
        $this->pdo->exec("UPDATE cash_documents SET issue_date='2026-03-01',status='posted',counter_account_code='501.997' WHERE id=$cash");
        $this->pdo->exec("UPDATE supplier SET dimensions_enabled=1 WHERE id=$this->supplier");
        $this->pdo->exec("INSERT INTO dimension_types (supplier_id,code,name,show_on_documents)
            VALUES ($this->supplier,'D$this->ic','Oblast',1)");
        $type = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO dimension_values (supplier_id,type_id,code,name)
            VALUES ($this->supplier,$type,'PRA','Praha')");
        $value = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO document_dimensions (supplier_id,doc_type,doc_id,item_no,dimension_type_id,dimension_value_id)
            VALUES ($this->supplier,'cash_document',$cash,0,$type,$value)");
        $result = $this->service->recommend($this->supplier, $id);
        self::assertSame('501.997', $result['expense_account_code']);
        self::assertSame([$type => $value], $result['dimensions']);
        $this->pdo->exec("UPDATE chart_of_accounts SET is_active=0 WHERE supplier_id=$this->supplier AND account_code='501.997'");
        $this->pdo->exec("UPDATE dimension_values SET is_active=0 WHERE id=$value");
        $result = $this->service->recommend($this->supplier, $id);
        self::assertNull($result['expense_account_code']);
        self::assertSame([], $result['dimensions']);
    }
}
