<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Invoice;

use MyInvoice\Action\Invoice\CancelInvoiceAction;
use MyInvoice\Action\Invoice\CreateInvoiceAction;
use MyInvoice\Action\Invoice\GetInvoiceAction;
use MyInvoice\Action\Invoice\UpdateInvoiceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Invoice\RecyclingFeeReport;
use MyInvoice\Support\PaymentMethods;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Řádek recyklačního příspěvku (zákon č. 542/2020 Sb., § 73) na cestě API:
 * POST /api/invoices doplní řádek pod skladovou položku, PUT srovná množství a odebere
 * řádek zboží, které z dokladu zmizelo, dobropis řádky převezme i s vazbou.
 *
 * Test běží bez obalové transakce (akce si otevírají vlastní, viz
 * {@see OssManualReviewEditorApiTest}); izolovaný dodavatel se v tearDown smaže celý.
 * Data jsou syntetická.
 */
#[Group('integration')]
final class RecyclingFeeLinesApiTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const DATE = '2096-03-10';
    private const VAT_21 = 'CZ-21';

    private Connection $db;
    private CreateInvoiceAction $create;
    private GetInvoiceAction $get;
    private UpdateInvoiceAction $update;
    private CancelInvoiceAction $cancel;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $clientId = 0;
    private int $czkId = 0;
    private int $eurId = 0;
    private int $vatRateId = 0;
    private int $baselineCurrencyId = 0;

    protected function setUp(): void
    {
        $c = Bootstrap::buildContainer();
        $this->db = $c->get(Connection::class);
        if (!$this->db->hasColumn('invoice_items', 'fee_type_id')) {
            self::markTestSkipped('Chybí migrace 2408.');
        }
        $this->create = $c->get(CreateInvoiceAction::class);
        $this->get = $c->get(GetInvoiceAction::class);
        $this->update = $c->get(UpdateInvoiceAction::class);
        $this->cancel = $c->get(CancelInvoiceAction::class);

        $pdo = $this->db->pdo();
        $source = $pdo->query('SELECT id, default_currency_id FROM supplier ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->baselineCurrencyId = (int) ($source['default_currency_id'] ?? 0);
        $this->userId = (int) $pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $countryId = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $stmt = $pdo->prepare('SELECT id FROM vat_rates WHERE code = ?');
        $stmt->execute([self::VAT_21]);
        $this->vatRateId = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $this->vatRateId);

        $this->supplierId = $this->createIsolatedSupplier($pdo, (int) $source['id']);
        $pdo->prepare("UPDATE supplier SET company_name = 'Syntetická firma recyklace', display_name = 'Syntetická firma recyklace', stock_enabled = 1 WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->setVatPayerAt($pdo, $this->supplierId, '1900-01-01', true);
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default) VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 2, 1, 1)")
            ->execute([$this->supplierId]);
        $this->czkId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default) VALUES (?, 'EUR', 'EUR', '€', 'Euro', 'Euro', 2, 1, 0)")
            ->execute([$this->supplierId]);
        $this->eurId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([$this->czkId, $this->supplierId]);
        $pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, currency_default_id, main_email, language, is_customer) VALUES (?, 'Syntetický odběratel recyklace', 'Testovací 1', 'Praha', '11000', ?, ?, 'recykl@example.test', 'cs', 1)")
            ->execute([$this->supplierId, $countryId, $this->czkId]);
        $this->clientId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->supplierId === 0) {
            return;
        }
        $pdo = $this->db->pdo();
        $s = [$this->supplierId];
        $pdo->prepare('DELETE ii FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ?')->execute($s);
        $pdo->prepare('UPDATE invoices SET parent_invoice_id = NULL WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM invoices WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM client_revenue_cache WHERE client_id = ?')->execute([$this->clientId]);
        $pdo->prepare('DELETE FROM stock_item_fees WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM stock_items WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM stock_fee_types WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM clients WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([$this->baselineCurrencyId, $this->supplierId]);
        $pdo->prepare('DELETE FROM currencies WHERE supplier_id = ?')->execute($s);
        $pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute($s);
        $this->db->close();
    }

    public function testCreateAddsFeeRowRightUnderStockLine(): void
    {
        $type = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', 'Skupina 5');
        $card = $this->card('Rychlovarná konvice', null, [$type => 4.50]);

        $created = $this->post($this->payload([
            $this->line('Konvice', 3, 890, $card),
            $this->line('Doprava', 1, 150),
        ]));
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        $items = $this->items((int) $created['body']['id']);

        self::assertCount(3, $items);
        self::assertSame(['Konvice', 'Recyklační příspěvek: Malá elektrozařízení', 'Doprava'], array_column($items, 'description'));
        $fee = $items[1];
        self::assertSame($type, (int) $fee['fee_type_id']);
        self::assertSame((int) $items[0]['id'], (int) $fee['parent_item_id']);
        self::assertEqualsWithDelta(3.0, (float) $fee['quantity'], 0.0001);
        self::assertEqualsWithDelta(4.50, (float) $fee['unit_price_without_vat'], 0.0001);
        self::assertSame($this->vatRateId, (int) $fee['vat_rate_id'], 'Příspěvek má sazbu DPH řádku zboží.');
        self::assertEqualsWithDelta(13.50, (float) $fee['total_without_vat'], 0.001);
        self::assertSame('piece', $fee['fee_rate_basis']);
        self::assertEqualsWithDelta(4.50, (float) $fee['fee_rate'], 0.0001);
        self::assertSame('CZK', $fee['fee_rate_currency']);
        self::assertNull($fee['fee_exchange_rate']);
        self::assertSame('Skupina 5', $fee['fee_collective_category']);
        self::assertNull($items[0]['fee_type_id']);
        self::assertNull($items[2]['parent_item_id']);
    }

    public function testRatePerKgUsesCardWeight(): void
    {
        $type = $this->feeType('BAT-KG', 'Přenosné baterie', 'kg', null);
        $card = $this->card('Akumulátor', 2500, [$type => 8.00]);

        $created = $this->post($this->payload([$this->line('Akumulátor', 2, 1200, $card)]));
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        $fee = $this->items((int) $created['body']['id'])[1];

        self::assertSame('kg', $fee['fee_rate_basis']);
        self::assertEqualsWithDelta(2.5, (float) $fee['fee_weight_kg'], 0.0001);
        self::assertEqualsWithDelta(8.00, (float) $fee['fee_rate'], 0.0001);
        self::assertEqualsWithDelta(20.00, (float) $fee['unit_price_without_vat'], 0.0001, '8 Kč/kg × 2,5 kg');
        self::assertEqualsWithDelta(2.0, (float) $fee['quantity'], 0.0001);
    }

    public function testRatePerKgWithoutCardWeightWarnsAndAddsNothing(): void
    {
        $type = $this->feeType('BAT-KG', 'Přenosné baterie', 'kg', null);
        $card = $this->card('Akumulátor bez hmotnosti', null, [$type => 8.00]);

        $created = $this->post($this->payload([$this->line('Akumulátor', 2, 1200, $card)]));
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        self::assertCount(1, $this->items((int) $created['body']['id']));
        self::assertContains('recycling_fee_weight_missing', $created['body']['_warnings'] ?? []);
    }

    public function testForeignCurrencyConvertsCzkRateByDocumentRate(): void
    {
        $type = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', null);
        $card = $this->card('Rychlovarná konvice', null, [$type => 5.00]);

        $body = $this->payload([$this->line('Kettle', 4, 36, $card)]);
        $body['currency_id'] = $this->eurId;
        $body['exchange_rate'] = 25.0;
        $body['language'] = 'en';
        $created = $this->post($body);
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        $fee = $this->items((int) $created['body']['id'])[1];

        self::assertSame('Recycling fee: Malá elektrozařízení', $fee['description']);
        self::assertEqualsWithDelta(0.20, (float) $fee['unit_price_without_vat'], 0.0001, '5 CZK / 25 CZK/EUR');
        self::assertEqualsWithDelta(5.00, (float) $fee['fee_rate'], 0.0001, 'Původní sazba v Kč zůstává pro tisk.');
        self::assertSame('CZK', $fee['fee_rate_currency']);
        self::assertEqualsWithDelta(25.0, (float) $fee['fee_exchange_rate'], 0.000001);
    }

    public function testPutSyncsQuantityAndDropsFeeOfRemovedGoods(): void
    {
        $type = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', null);
        $card = $this->card('Rychlovarná konvice', null, [$type => 4.50]);
        $created = $this->post($this->payload([$this->line('Konvice', 3, 890, $card), $this->line('Doprava', 1, 150)]));
        $id = (int) $created['body']['id'];

        // Round-trip jako z GET: řádek příspěvku nese parent_item_id, ne index.
        $items = $this->items($id);
        $items[0]['quantity'] = 5;
        $put = $this->put($id, $this->payload($items));
        self::assertSame(200, $put['status'], (string) json_encode($put['body']));
        $after = $this->items($id);
        self::assertCount(3, $after);
        self::assertEqualsWithDelta(5.0, (float) $after[1]['quantity'], 0.0001, 'Množství příspěvku jde za zbožím.');
        self::assertSame((int) $after[0]['id'], (int) $after[1]['parent_item_id'], 'Vazba přežije DELETE + INSERT.');

        // Zboží pryč → jeho příspěvek pryč, ostatní řádky zůstanou.
        $put = $this->put($id, $this->payload([$after[1], $after[2]]));
        self::assertSame(200, $put['status'], (string) json_encode($put['body']));
        self::assertSame(['Doprava'], array_column($this->items($id), 'description'));
    }

    public function testEditorModeKeepsManualChanges(): void
    {
        $type = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', null);
        $card = $this->card('Rychlovarná konvice', null, [$type => 4.50]);
        $created = $this->post($this->payload([$this->line('Konvice', 3, 890, $card)]));
        $id = (int) $created['body']['id'];

        $items = $this->items($id);
        $items[1]['unit_price_without_vat'] = 6.00;
        $items[1]['quantity'] = 1;
        $body = $this->payload($items);
        $body['recycling_fees_auto'] = false;
        self::assertSame(200, $this->put($id, $body)['status']);
        $after = $this->items($id);
        self::assertEqualsWithDelta(6.00, (float) $after[1]['unit_price_without_vat'], 0.0001);
        self::assertEqualsWithDelta(1.0, (float) $after[1]['quantity'], 0.0001);
        self::assertSame((int) $after[0]['id'], (int) $after[1]['parent_item_id']);

        // Ručně odebraný řádek editor nevrátí.
        $body = $this->payload([$after[0]]);
        $body['recycling_fees_auto'] = false;
        self::assertSame(200, $this->put($id, $body)['status']);
        self::assertCount(1, $this->items($id));
    }

    public function testCreditNoteCarriesFeeRowsAndReportNetsThem(): void
    {
        $type = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', 'Skupina 5');
        $card = $this->card('Rychlovarná konvice', null, [$type => 4.50]);
        $created = $this->post($this->payload([$this->line('Konvice', 3, 890, $card)]));
        $id = (int) $created['body']['id'];
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', varsymbol = ? WHERE id = ?")
            ->execute(['RF' . random_int(100000, 999999), $id]);

        $response = ($this->cancel)(
            $this->request('POST', ['mode' => 'credit_note', 'reason' => 'Vrácení zboží']),
            new Psr7Response(),
            ['id' => (string) $id],
        );
        $cn = self::decode($response);
        self::assertSame(201, $cn['status'], (string) json_encode($cn['body']));
        $creditNoteId = (int) $cn['body']['credit_note_id'];
        $items = $this->items($creditNoteId);
        self::assertCount(2, $items);
        self::assertSame($type, (int) $items[1]['fee_type_id']);
        self::assertSame((int) $items[0]['id'], (int) $items[1]['parent_item_id'], 'Vazba míří na řádek dobropisu.');
        self::assertEqualsWithDelta(-3.0, (float) $items[1]['quantity'], 0.0001);
        self::assertEqualsWithDelta(4.50, (float) $items[1]['fee_rate'], 0.0001);

        // Přehled za období: prodej 3 ks, vratka 1 ks z dobropisu po úpravě.
        $this->db->pdo()->prepare('UPDATE invoice_items SET quantity = -1, total_without_vat = -4.5 WHERE id = ?')->execute([(int) $items[1]['id']]);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued', tax_date = ? WHERE id = ?")->execute([self::DATE, $creditNoteId]);
        $report = Bootstrap::buildContainer()->get(RecyclingFeeReport::class)->summary($this->supplierId, '2096-01-01', '2096-12-31');
        self::assertCount(1, $report['types']);
        self::assertEqualsWithDelta(3.0, $report['types'][0]['sold_quantity'], 0.0001);
        self::assertEqualsWithDelta(1.0, $report['types'][0]['returned_quantity'], 0.0001);
        self::assertEqualsWithDelta(2.0, $report['types'][0]['quantity'], 0.0001);
        self::assertEqualsWithDelta(9.0, $report['types'][0]['amount_czk'], 0.001);
        self::assertSame('Skupina 5', $report['categories'][0]['collective_category']);
        self::assertSame(2, $report['totals']['documents']);
    }

    public function testFirmWithoutRecyclingFeeTypeSeesNoChange(): void
    {
        // Poplatek na kartě je, ale typ není označený jako recyklační příspěvek.
        $type = $this->feeType('AUTOR', 'Autorský poplatek', 'piece', null, false);
        $card = $this->card('Flash disk', null, [$type => 3.00]);
        $created = $this->post($this->payload([$this->line('Flash disk', 2, 300, $card)]));
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        $items = $this->items((int) $created['body']['id']);
        self::assertCount(1, $items);
        self::assertNull($items[0]['fee_type_id']);
        self::assertNull($items[0]['parent_item_id']);
        self::assertArrayNotHasKey('_warnings', array_filter($created['body'], static fn ($v): bool => $v !== []));
    }

    public function testPdfPrintsRateDetailAndSummaryOnlyWhenDocumentHasFees(): void
    {
        $small = $this->feeType('EEE-MALE', 'Malá elektrozařízení', 'piece', 'Skupina 5');
        $batt = $this->feeType('BAT-KG', 'Přenosné baterie', 'kg', 'Baterie');
        $kettle = $this->card('Rychlovarná konvice', null, [$small => 5.00]);
        $pack = $this->card('Akumulátor', 2500, [$batt => 8.00]);

        $body = $this->payload([$this->line('Kettle', 4, 36, $kettle), $this->line('Battery pack', 2, 48, $pack), $this->line('Shipping', 1, 10)]);
        $body['currency_id'] = $this->eurId;
        $body['exchange_rate'] = 25.0;
        $created = $this->post($body);
        self::assertSame(201, $created['status'], (string) json_encode($created['body']));
        $html = $this->pdfHtml((int) $created['body']['id']);

        self::assertStringContainsString('Recyklační příspěvky celkem', $html);
        self::assertStringContainsString("Sazba: 5,00\u{00A0}CZK/ks, kurz 25,000\u{00A0}CZK/EUR", $html);
        self::assertStringContainsString("Sazba: 2,5\u{00A0}kg × 8,00\u{00A0}CZK/kg, kurz 25,000\u{00A0}CZK/EUR", $html);
        // 4 ks × 5 Kč = 20 Kč (0,80 EUR), 2 ks × 2,5 kg × 8 Kč = 40 Kč (1,60 EUR).
        self::assertMatchesRegularExpression('/Malá elektrozařízení.{0,200}0,80&nbsp;EUR.{0,120}20,00&nbsp;CZK/su', $html);
        self::assertMatchesRegularExpression('/Přenosné baterie.{0,200}1,60&nbsp;EUR.{0,120}40,00&nbsp;CZK/su', $html);
        self::assertMatchesRegularExpression('/2,40&nbsp;EUR.{0,120}60,00&nbsp;CZK/su', $html);
        $this->maybeKeepPdf((int) $created['body']['id'], 'recykl-eur.pdf');

        $plain = $this->post($this->payload([$this->line('Služba', 1, 1000)]));
        self::assertStringNotContainsString('recycling-fees', $this->pdfHtml((int) $plain['body']['id']));
    }

    public function testEnglishPdfLabels(): void
    {
        $small = $this->feeType('EEE-MALE', 'Small electrical equipment', 'piece', null);
        $kettle = $this->card('Kettle', null, [$small => 4.50]);
        $body = $this->payload([$this->line('Kettle', 3, 890, $kettle)]);
        $body['language'] = 'en';
        $created = $this->post($body);
        $html = $this->pdfHtml((int) $created['body']['id']);
        self::assertStringContainsString('Recycling fees total', $html);
        self::assertStringContainsString('Recycling fee: Small electrical equipment', $html);
        self::assertStringContainsString("Rate: 4.50\u{00A0}CZK/pc", $html);
        $this->maybeKeepPdf((int) $created['body']['id'], 'recykl-czk-en.pdf');
    }

    private function pdfHtml(int $invoiceId): string
    {
        $c = Bootstrap::buildContainer();
        $invoice = $c->get(\MyInvoice\Repository\InvoiceRepository::class)->find($invoiceId, includeImportedCzk: true);
        self::assertNotNull($invoice);
        return $c->get(\MyInvoice\Service\Pdf\InvoicePdfRenderer::class)->renderHtml($invoice, includeCss: false);
    }

    /** Vizuální kontrola: s RECYKL_PDF_DIR se vyrenderované PDF uloží do adresáře. */
    private function maybeKeepPdf(int $invoiceId, string $name): void
    {
        $dir = (string) getenv('RECYKL_PDF_DIR');
        if ($dir === '') {
            return;
        }
        Bootstrap::buildContainer()->get(\MyInvoice\Service\Pdf\InvoicePdfRenderer::class)
            ->renderUnsignedInvoiceOnly($invoiceId, rtrim($dir, '/') . '/' . $name);
    }

    // ── data ─────────────────────────────────────────────────────────────────

    private function feeType(string $code, string $name, string $basis, ?string $category, bool $recycling = true): int
    {
        $this->db->pdo()->prepare(
            'INSERT INTO stock_fee_types (supplier_id, code, name, vat_rate_id, is_recycling_fee, rate_basis, collective_category)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$this->supplierId, $code, $name, $this->vatRateId, $recycling ? 1 : 0, $basis, $category]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<int,float> $fees typ => sazba v Kč */
    private function card(string $name, ?int $weightG, array $fees): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO stock_items (supplier_id, sku, name, unit, weight_g) VALUES (?, ?, ?, "ks", ?)')
            ->execute([$this->supplierId, 'RF-' . random_int(100000, 999999), $name, $weightG]);
        $id = (int) $pdo->lastInsertId();
        foreach ($fees as $typeId => $amount) {
            $pdo->prepare('INSERT INTO stock_item_fees (supplier_id, stock_item_id, fee_type_id, amount, currency_code, vat_included) VALUES (?, ?, ?, ?, "CZK", 0)')
                ->execute([$this->supplierId, $id, $typeId, $amount]);
        }
        return $id;
    }

    /** @return array<string,mixed> */
    private function line(string $description, float $qty, float $price, ?int $stockItemId = null): array
    {
        return [
            'description'            => $description,
            'quantity'               => $qty,
            'unit'                   => 'ks',
            'unit_price_without_vat' => $price,
            'vat_rate_id'            => $this->vatRateId,
            'stock_item_id'          => $stockItemId,
        ];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private function payload(array $items): array
    {
        return [
            'invoice_type'       => 'invoice',
            'client_id'          => $this->clientId,
            'issue_date'         => self::DATE,
            'tax_date'           => self::DATE,
            'due_date'           => '2096-03-24',
            'currency_id'        => $this->czkId,
            'reverse_charge'     => false,
            'prices_include_vat' => false,
            'payment_method'     => PaymentMethods::DEFAULT,
            'language'           => 'cs',
            'items'              => array_values($items),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function items(int $invoiceId): array
    {
        $response = ($this->get)($this->request('GET'), new Psr7Response(), ['id' => (string) $invoiceId]);
        $decoded = self::decode($response);
        self::assertSame(200, $decoded['status']);
        return array_values($decoded['body']['items'] ?? []);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function post(array $body): array
    {
        return self::decode(($this->create)($this->request('POST', $body), new Psr7Response()));
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function put(int $id, array $body): array
    {
        return self::decode(($this->update)($this->request('PUT', $body), new Psr7Response(), ['id' => (string) $id]));
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, array $body = []): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/api/invoices')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');

        return $body !== [] ? $request->withParsedBody($body) : $request;
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
