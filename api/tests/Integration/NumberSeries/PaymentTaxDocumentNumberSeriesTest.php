<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\NumberSeries;

use MyInvoice\Action\Invoice\IssueInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Invoice\InvoiceSeriesCompletenessService;
use MyInvoice\Service\Invoice\PaymentTaxDocumentCreator;
use MyInvoice\Service\Invoice\VarsymbolGenerator;
use MyInvoice\Service\NumberSeries\NumberSeriesService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Vlastní řada daňových dokladů k přijaté platbě (druh `payment_tax_document`, issue #553).
 *
 * Firma s výchozí řadou druhu čísluje vydaný daňový doklad k platbě zálohy z ní, ať doklad
 * vznikl automaticky po úhradě zálohy, nebo ručně k platbě (detail zálohy, API, MCP
 * `create_payment_tax_document` jdou týmž {@see PaymentTaxDocumentCreator}). Firma bez řady
 * čísluje dál řadou faktur, beze změny. Kontrola úplnosti hlásí řadu samostatně.
 *
 * Izolovaný supplier BEZ obalové transakce: IssueInvoiceAction si řídí vlastní transakci.
 * Úklid v tearDown v pořadí FK závislostí.
 */
#[Group('integration')]
final class PaymentTaxDocumentNumberSeriesTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private IssueInvoiceAction $issueAction;
    private PaymentTaxDocumentCreator $ddkp;
    private InvoicePaymentService $payments;
    private NumberSeriesService $series;
    private VarsymbolGenerator $varsymbol;
    private InvoiceSeriesCompletenessService $completeness;

    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $vatRateId = 0;
    private int $userId = 0;
    private string $today = '';

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $container = Bootstrap::buildContainer();
            $this->db = $container->get(Connection::class);
            $this->issueAction = $container->get(IssueInvoiceAction::class);
            $this->ddkp = $container->get(PaymentTaxDocumentCreator::class);
            $this->payments = $container->get(InvoicePaymentService::class);
            $this->series = $container->get(NumberSeriesService::class);
            $this->varsymbol = $container->get(VarsymbolGenerator::class);
            $this->completeness = $container->get(InvoiceSeriesCompletenessService::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->currencyId = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $this->vatRateId  = (int) ($pdo->query(
            'SELECT id FROM vat_rates WHERE rate_percent = 21 AND is_reverse_charge = 0 ORDER BY valid_from DESC LIMIT 1'
        )->fetchColumn() ?: 0);
        $czId = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0 || $this->currencyId === 0 || $this->vatRateId === 0 || $czId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user/currency/vat_rate/country).');
        }
        $this->today = (new \DateTimeImmutable('today'))->format('Y-m-d');

        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare(
            "UPDATE supplier SET stock_enabled = 0, accounting_mode = 'tax_evidence',
                    invoice_number_format = '{YYYY}{CCCC}', proforma_number_format = 'Z{YYYY}{CCCC}',
                    credit_note_number_format = 'D{YYYY}{CCCC}', invoice_number_period = 'year',
                    simplified_number_format = NULL, proforma_payment_document = 'always_tax_document'
              WHERE id = ?"
        )->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);

        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, currency_default_id,
                 ic, dic, main_email, language, is_customer, is_vendor, is_vat_payer)
             VALUES (?, "Zálohy s.r.o.", "Testovací 1", "Praha", "11000", ?, ?, "10000004",
                     "CZ10000004", "zalohy@example.com", "cs", 1, 0, 1)'
        )->execute([$this->supplierId, $czId, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->supplierId === 0) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sid = $this->supplierId;
        $pdo->prepare('DELETE ii FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ?')
            ->execute([$sid]);
        $pdo->prepare('DELETE FROM invoice_payments WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare("DELETE FROM invoices WHERE supplier_id = ? AND invoice_type = 'tax_document'")->execute([$sid]);
        $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM invoice_counters WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM number_series WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM clients WHERE supplier_id = ?')->execute([$sid]);
        $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$sid]);
        $this->db->close();
    }

    public function testWithoutOwnSeriesPaymentTaxDocumentUsesInvoiceSeries(): void
    {
        $proformaId = $this->issuedProforma();
        $taxDocId = $this->ddkp->createForPayment($this->payment($proformaId), $this->userId);

        $preview = $this->varsymbol->previewForInvoice($this->supplierId, ['invoice_type' => 'tax_document']);
        $res = $this->issue($taxDocId);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));

        $row = $this->invoiceRow($taxDocId);
        $year = substr($this->today, 0, 4);
        self::assertSame($year . '0001', $row['varsymbol'], 'Bez vlastní řady jde doklad k platbě řadou faktur.');
        self::assertSame($preview, $row['varsymbol'], 'Náhled musí ukázat číslo, které doklad dostal.');
        self::assertNull($row['number_series_id']);

        // Následující faktura pokračuje ve společné řadě.
        $invoiceId = $this->draftInvoice();
        self::assertSame(200, $this->issue($invoiceId)['status']);
        self::assertSame($year . '0002', $this->invoiceRow($invoiceId)['varsymbol']);

        $options = $this->series->options($this->supplierId, 'payment_tax_document');
        self::assertSame('invoice', $options['kind'], 'Bez vlastní řady editor nabízí řady faktur.');
    }

    public function testManualPaymentTaxDocumentTakesOwnSeries(): void
    {
        $created = $this->series->create($this->supplierId, ['doc_kind' => 'payment_tax_document', 'name' => 'Doklady k platbě'], $this->userId);
        self::assertSame('DD{YYYY}{MM}{CC}', $created['template'], 'Výchozí tvar čísla druhu.');
        self::assertSame('month', $created['period']);
        self::assertTrue($created['is_default'], 'První řada druhu se stává výchozí.');

        $proformaId = $this->issuedProforma();
        $taxDocId = $this->ddkp->createForPayment($this->payment($proformaId), $this->userId);
        $preview = $this->varsymbol->previewForInvoice($this->supplierId, ['invoice_type' => 'tax_document']);
        $res = $this->issue($taxDocId);
        self::assertSame(200, $res['status'], json_encode($res['body'], JSON_UNESCAPED_UNICODE));

        $expected = 'DD' . substr($this->today, 0, 4) . substr($this->today, 5, 2) . '01';
        $row = $this->invoiceRow($taxDocId);
        self::assertSame($expected, $row['varsymbol']);
        self::assertSame($preview, $row['varsymbol']);
        self::assertSame((int) $created['id'], (int) $row['number_series_id']);

        // Faktura řadu daňových dokladů nespotřebuje a jde dál řadou faktur.
        $invoiceId = $this->draftInvoice();
        self::assertSame(200, $this->issue($invoiceId)['status']);
        $invoice = $this->invoiceRow($invoiceId);
        self::assertSame(substr($this->today, 0, 4) . '0001', $invoice['varsymbol']);
        self::assertNull($invoice['number_series_id']);

        $options = $this->series->options($this->supplierId, 'payment_tax_document');
        self::assertSame('payment_tax_document', $options['kind']);
        self::assertSame((int) $created['id'], $options['default_id']);

        // Úplnost: řada daňových dokladů je samostatný řádek, ne mezera v řadě faktur.
        $report = $this->series->completeness($this->supplierId, (int) substr($this->today, 0, 4));
        $own = array_values(array_filter($report['series'], static fn (array $s): bool => $s['number_series_id'] === (int) $created['id']));
        self::assertCount(1, $own);
        self::assertSame(['payment_tax_document'], $own[0]['types']);
        self::assertSame(1, $own[0]['buckets'][0]['used_count']);
        self::assertSame(0, $own[0]['buckets'][0]['missing_total']);
        $issued = array_values(array_filter(
            $this->completeness->build($this->supplierId, (int) substr($this->today, 0, 4)),
            static fn (array $r): bool => ($r['number_series_id'] ?? null) === (int) $created['id'],
        ));
        self::assertCount(1, $issued, 'Report úplnosti vydaných dokladů hlásí řadu samostatně.');
        self::assertSame(['payment_tax_document'], $issued[0]['types']);
    }

    public function testAutomaticPaymentTaxDocumentTakesOwnSeries(): void
    {
        $created = $this->series->create($this->supplierId, [
            'doc_kind' => 'payment_tax_document', 'name' => 'DDKP', 'template' => 'DP{YY}{CCCC}', 'period' => 'year',
        ], $this->userId);
        self::assertTrue($created['is_default']);

        $proformaId = $this->issuedProforma();
        $result = $this->payments->recordPayment($proformaId, 605.0, $this->today, ['source' => 'manual', 'created_by' => $this->userId]);
        $stmt = $this->db->pdo()->prepare("SELECT id FROM invoices WHERE parent_invoice_id = ? AND invoice_type = 'tax_document'");
        $stmt->execute([$proformaId]);
        $taxDocId = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $taxDocId, 'Úhrada zálohy založí daňový doklad k platbě: ' . json_encode($result));

        self::assertSame(200, $this->issue($taxDocId)['status']);
        $row = $this->invoiceRow($taxDocId);
        self::assertSame('DP' . substr($this->today, 2, 2) . '0001', $row['varsymbol']);
        self::assertSame((int) $created['id'], (int) $row['number_series_id']);
    }

    public function testDeletingUnusedDefaultSeriesReturnsToInvoiceSeries(): void
    {
        $created = $this->series->create($this->supplierId, ['doc_kind' => 'payment_tax_document', 'name' => 'DDKP'], $this->userId);
        self::assertTrue($created['can_delete'], 'Nepoužitou výchozí řadu druhu se záložní řadou jde smazat.');
        $this->series->delete($this->supplierId, (int) $created['id'], $this->userId);

        $proformaId = $this->issuedProforma();
        $taxDocId = $this->ddkp->createForPayment($this->payment($proformaId), $this->userId);
        self::assertSame(200, $this->issue($taxDocId)['status']);
        self::assertSame(substr($this->today, 0, 4) . '0001', $this->invoiceRow($taxDocId)['varsymbol']);
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private function issue(int $id): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/invoices/' . $id . '/issue')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $response = ($this->issueAction)($request, new Psr7Response(), ['id' => (string) $id]);
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** @return array<string,mixed> */
    private function invoiceRow(int $id): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT status, varsymbol, number_series_id FROM invoices WHERE id = ?');
        $stmt->execute([$id]);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function draftInvoice(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, language, status,
                 total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, "invoice", ?, ?, ?, ?, ?, 0, "cs", "draft", 1000, 210, 1210, ?)'
        )->execute([$this->supplierId, $this->clientId, $this->today, $this->today, $this->today, $this->currencyId, $this->userId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Služby", 1, "ks", 1000, ?, 21, 1000, 210, 1210, 0)'
        )->execute([$id, $this->vatRateId]);
        return $id;
    }

    /** Vystavená zálohová faktura s jednou 21% položkou. */
    private function issuedProforma(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, due_date,
                 currency_id, reverse_charge, language, status,
                 total_without_vat, total_vat, total_with_vat, created_by)
             VALUES (?, ?, "proforma", ?, ?, ?, ?, 0, "cs", "issued", 1000, 210, 1210, ?)'
        )->execute([
            $this->supplierId,
            'Z' . substr($this->today, 0, 4) . str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT),
            $this->clientId,
            $this->today,
            $this->today,
            $this->currencyId,
            $this->userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot, total_without_vat, total_vat, total_with_vat, order_index)
             VALUES (?, "Záloha na služby", 1, "ks", 1000, ?, 21, 1000, 210, 1210, 0)'
        )->execute([$id, $this->vatRateId]);
        return $id;
    }

    private function payment(int $invoiceId): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO invoice_payments
                (supplier_id, invoice_id, paid_on, amount, currency, source, created_by)
             VALUES (?, ?, ?, 605, "CZK", "manual", ?)'
        )->execute([$this->supplierId, $invoiceId, $this->today, $this->userId]);
        return (int) $this->db->pdo()->lastInsertId();
    }
}
