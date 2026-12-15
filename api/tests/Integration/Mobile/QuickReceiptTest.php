<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mobile;

use DI\Container;
use MyInvoice\Action\Eet\EetCapabilitiesAction;
use MyInvoice\Action\Eet\EetPaymentHistoryAction;
use MyInvoice\Action\Eet\EetRecordAction;
use MyInvoice\Action\Invoice\PublicReceiptAction;
use MyInvoice\Action\Invoice\ReceiptLinkAction;
use MyInvoice\Action\Mobile\CancelQuickReceiptAction;
use MyInvoice\Action\Mobile\QuickReceiptAction;
use MyInvoice\Action\Mobile\PosReceiptReturnAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Eet\EetCorrectionService;
use MyInvoice\Service\Eet\EetCredentialProvider;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\Eet\Transport\EetTransportInterface;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Mobile\QuickReceiptService;
use MyInvoice\Service\Pdf\CashDocumentPdfRenderer;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Pdf\ReportPdfRendererBase;
use MyInvoice\Service\Stock\StockDocumentService;
use MyInvoice\Service\Stock\StockLevelService;
use MyInvoice\Tests\Support\ScriptedEetTransport;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Symfony\Component\Clock\MockClock;

/**
 * Rychlá účtenka (POST /api/mobile/receipts), veřejná účtenka /r/{token}, údaje EET
 * na PDF dokladu a pokladního dokladu a souhrn EET pro Domů. Skutečné akce a služby
 * nad izolovanou firmou plátce DPH, transport EET skriptovaný, čas z MockClocku.
 * Syntetická data.
 */
#[Group('integration')]
final class QuickReceiptTest extends TestCase
{
    private Container $container;
    private Connection $db;
    private MockClock $clock;
    private int $supplierId = 0;
    private int $otherSupplierId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    private int $deviceId = 0;
    private int $registerId = 0;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->clock = new MockClock(new \DateTimeImmutable('2026-11-02 10:00:00', new \DateTimeZone('Europe/Prague')));
        $this->container->set(EetTransportInterface::class, new ScriptedEetTransport());
        $this->container->set(EetCredentialProvider::class, ScriptedEetTransport::credentials());
        $this->container->set(ClockInterface::class, $this->clock);
        $this->db = $this->container->get(Connection::class);
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $this->userId);

        $this->supplierId = $this->supplier('Synthetic Účtenky s.r.o.');
        $this->otherSupplierId = $this->supplier('Synthetic Cizí s.r.o.');
        $this->currencyId = (int) $this->scalar("SELECT id FROM currencies WHERE supplier_id = ? AND code = 'CZK'", [$this->supplierId]);

        $pdo->prepare("INSERT INTO eet_units (supplier_id, unit_number, name, kind, valid_from) VALUES (?, 11, 'Provozovna', 'premises', '2026-01-01')")
            ->execute([$this->supplierId]);
        $unitId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO eet_devices (supplier_id, unit_id, code, name) VALUES (?, ?, ?, 'Mobil')")
            ->execute([$this->supplierId, $unitId, 'M' . substr(bin2hex(random_bytes(6)), 0, 10)]);
        $this->deviceId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO eet_settings (supplier_id, enabled, environment, eic, active_from, regime, default_device_id)
             VALUES (?, 1, 'playground', 'CZ00000019', '2026-01-01', 'standard', ?)"
        )->execute([$this->supplierId, $this->deviceId]);

        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $this->registerId = $this->container->get(CashRegisterService::class)
            ->create($this->supplierId, ['name' => 'Pokladna', 'account_code' => '211', 'is_default' => true]);
        $pdo->prepare('UPDATE eet_devices SET cash_register_id = ? WHERE id = ?')->execute([$this->registerId, $this->deviceId]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ([$this->supplierId, $this->otherSupplierId] as $supplierId) {
            if ($supplierId !== 0) {
                $pdo->prepare('UPDATE invoices SET parent_invoice_id = NULL WHERE supplier_id = ?')->execute([$supplierId]);
                // Vlastní měna firmy je zároveň její výchozí; kruh se rozpojí cizí CZK.
                $pdo->prepare("UPDATE supplier SET default_currency_id = (SELECT id FROM currencies WHERE code = 'CZK' AND supplier_id NOT IN (?, ?) ORDER BY id LIMIT 1) WHERE id = ?")
                    ->execute([$this->supplierId, $this->otherSupplierId, $supplierId]);
                self::deleteRows($pdo, 'supplier', $supplierId, 0);
            }
        }
        $this->db->close();
    }

    /** Hotovost, dvě sazby: jeden doklad s řádky, DPH z řádků, jedna úhrada, jeden PPD, jedna tržba. */
    public function testCashWithTwoRatesCreatesOneDocumentPaymentCashDocumentAndSale(): void
    {
        $response = $this->post($this->cashBody(), 'rcpt-cash-0001');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $json = $this->json($response);

        $invoiceId = (int) $json['invoice']['id'];
        $invoice = $this->row('SELECT * FROM invoices WHERE id = ?', [$invoiceId]);
        self::assertSame('1', (string) $invoice['is_simplified'], 'Bez odběratele zjednodušený daňový doklad.');
        self::assertSame('paid', $invoice['status']);
        self::assertSame('cash', $invoice['payment_method']);
        self::assertNotSame('', (string) $invoice['varsymbol']);
        self::assertSame('298.00', $invoice['total_with_vat']);
        self::assertSame('48.00', $invoice['total_vat'], 'DPH shora z řádků: 42 + 6.');
        self::assertSame([['21.00', '42.00', '242.00'], ['12.00', '6.00', '56.00']], $this->db->pdo()->query(
            'SELECT vat_rate_snapshot, total_vat, total_with_vat FROM invoice_items WHERE invoice_id = ' . $invoiceId . ' ORDER BY order_index, id'
        )->fetchAll(PDO::FETCH_NUM));
        self::assertSame('1', (string) $this->scalar('SELECT is_walk_in FROM clients WHERE id = ?', [(int) $invoice['client_id']]));

        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame('298.00', $this->scalar('SELECT total_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame('cash', $this->scalar('SELECT source FROM invoice_payments WHERE supplier_id = ?', [$this->supplierId]),
            'Úhrada z pokladního dokladu, ne druhá ruční úhrada.');
        self::assertSame($this->deviceId, (int) $this->scalar('SELECT device_id FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));

        self::assertSame('298.00', $json['payment']['amount']);
        self::assertSame('500.00', $json['payment']['received_amount']);
        self::assertSame('202.00', $json['payment']['change_amount']);
        self::assertNotNull($json['cash_document']);
        self::assertSame('confirmed', $json['states']['eet'], 'Odeslání po commitu.');
        self::assertSame('settled', $json['states']['money']);
        self::assertSame('paid', $json['states']['document']);
        self::assertStringContainsString('/r/', (string) $json['public_receipt_url']);
    }

    public function testCardPaymentHasNoCashDocument(): void
    {
        $response = $this->post(['channel' => 'card_terminal'] + $this->cashBody(withReceived: false), 'rcpt-card-0001');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $json = $this->json($response);
        self::assertNull($json['cash_document']);
        self::assertSame(0, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame('manual', $this->scalar('SELECT source FROM invoice_payments WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame('card', $this->scalar('SELECT payment_method FROM invoices WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame('card_terminal', $json['payment']['event']['channel']);
    }

    public function testCashTipHandedToStaffDoesNotChangePaymentOrChange(): void
    {
        $body = [
            'payment_received' => true,
            'confirmed_amount' => '298.00',
            'received_at' => '2026-11-02T09:50:00+01:00',
            'staff_cash_tip' => '22,50',
        ] + $this->cashBody();
        $response = $this->post($body, 'rcpt-staff-tip-01');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $receipt = $this->json($response);
        self::assertSame('298.00', $receipt['payment']['amount']);
        self::assertSame('500.00', $receipt['payment']['received_amount']);
        self::assertSame('202.00', $receipt['payment']['change_amount']);
        self::assertSame('22.50', $receipt['payment']['staff_cash_tip']);
        self::assertSame('48.00', $receipt['invoice']['total_vat']);
        self::assertSame('298.00', $this->scalar('SELECT total_amount FROM cash_documents WHERE id = ?', [$receipt['cash_document']['id']]));
        self::assertSame('298.00', $this->scalar('SELECT total_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame('22.50', $this->scalar('SELECT staff_cash_tip FROM quick_receipts WHERE id = ?', [$receipt['receipt_id']]));

        $replay = $this->post(['staff_cash_tip' => '22.50'] + $body, 'rcpt-staff-tip-01');
        self::assertSame(200, $replay->getStatusCode());
        self::assertSame('22.50', $this->json($replay)['payment']['staff_cash_tip']);
        self::assertSame(409, $this->post(['staff_cash_tip' => '23.50'] + $body, 'rcpt-staff-tip-01')->getStatusCode());
        self::assertSame(1, $this->rows('payment_events'));
    }

    public function testCashTipRejectsUnsupportedAmountsAndPayments(): void
    {
        $paid = ['payment_received' => true, 'confirmed_amount' => '298.00', 'received_at' => '2026-11-02T09:50:00+01:00'];
        $cash = $paid + $this->cashBody();
        $tip = ['staff_cash_tip' => '10.00'];
        $invalid = [
            ['staff_cash_tip' => '-1.00'] + $cash,
            ['staff_cash_tip' => '100000000.00'] + $cash,
            ['staff_cash_tip' => '1.001'] + $cash,
            ['staff_cash_tip' => 1.001] + $cash,
            $tip + $this->cashBody(),
            $tip + $paid + $this->cashBody(withReceived: false),
            ['channel' => 'card_terminal'] + $tip + $paid + $this->cashBody(withReceived: false),
            ['channel' => 'qr_in_person'] + $tip + $this->cashBody(withReceived: false),
        ];
        foreach ($invalid as $i => $request) {
            $response = $this->post($request, 'rcpt-invalid-staff-tip-' . $i);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('staff_cash_tip', $this->json($response)['error']['field']);
        }
        self::assertSame(0, $this->rows('quick_receipts'));
        self::assertSame(0, $this->rows('payment_events'));
    }

    public function testRepeatedKeyReturnsOriginalReceiptAndDifferentBodyConflicts(): void
    {
        $first = $this->json($this->post($this->cashBody(), 'rcpt-repeat-01'));
        $replay = $this->post($this->cashBody(), 'rcpt-repeat-01');
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getBody());
        $replayJson = $this->json($replay);
        self::assertTrue($replayJson['idempotent_replay']);
        self::assertSame($first['invoice']['id'], $replayJson['invoice']['id']);
        self::assertArrayNotHasKey('staff_cash_tip', $replayJson['payment']);
        self::assertSame(200, $this->post(['staff_cash_tip' => '0.00'] + $this->cashBody(), 'rcpt-repeat-01')->getStatusCode());
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(1, $this->rows('cash_documents'));

        $conflict = $this->post(['note' => 'jiné tělo'] + $this->cashBody(), 'rcpt-repeat-01');
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame('idempotency_conflict', $this->json($conflict)['error']['code']);
        self::assertSame(1, $this->rows('invoices'));
    }

    /** Úhrada poukazem / kreditem jde celou částkou do čerpání (cerp_zuct). */
    public function testStoredValuePaymentIsCreditDraw(): void
    {
        $response = $this->post(['channel' => 'stored_value'] + $this->cashBody(withReceived: false), 'rcpt-voucher-1');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('offset', $this->scalar('SELECT payment_method FROM invoices WHERE supplier_id = ?', [$this->supplierId]));
        $record = $this->row('SELECT total_amount, credit_draw_amount, credit_topup_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]);
        self::assertSame(['298.00', '298.00', null], [$record['total_amount'], $record['credit_draw_amount'], $record['credit_topup_amount']]);
    }

    /** Prodej hodnotového poukazu (skladová karta druhu stored_value) je platba určená k čerpání. */
    public function testStoredValueItemSaleIsCreditTopup(): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO stock_items (supplier_id, sku, name, unit, eet_item_kind) VALUES (?, 'VOUCHER', 'Dárkový kredit', 'ks', 'stored_value')"
        )->execute([$this->supplierId]);
        $stockItemId = (int) $this->db->pdo()->lastInsertId();
        $body = ['channel' => 'card_terminal', 'items' => [
            ['stock_item_id' => $stockItemId, 'quantity' => 1, 'unit_price' => '500', 'vat_rate' => 0],
            ['description' => 'Káva', 'quantity' => 1, 'unit_price' => '100', 'vat_rate' => 0],
        ]];
        $response = $this->post($body, 'rcpt-topup-001');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Dárkový kredit', $this->scalar('SELECT description FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE i.supplier_id = ? AND ii.stock_item_id = ?', [$this->supplierId, $stockItemId]));
        $record = $this->row('SELECT total_amount, credit_topup_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]);
        self::assertSame(['600.00', '500.00'], [$record['total_amount'], $record['credit_topup_amount']]);
    }

    /** Víceúčelový poukaz se sazbou DPH je chyba vstupu, účtenka nevznikne a nic se nepřepočítá. */
    public function testTaxedStoredValueItemIsRejected(): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO stock_items (supplier_id, sku, name, unit, eet_item_kind) VALUES (?, 'VOUCHER-TAX', 'Dárkový poukaz', 'ks', 'stored_value')"
        )->execute([$this->supplierId]);
        $stockItemId = (int) $this->db->pdo()->lastInsertId();
        $body = ['channel' => 'card_terminal', 'items' => [
            ['stock_item_id' => $stockItemId, 'quantity' => 1, 'unit_price' => '1210', 'vat_rate' => 21],
        ]];
        $response = $this->post($body, 'rcpt-voucher-taxed-1');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('jednoúčelový poukaz', (string) json_encode($this->json($response), JSON_UNESCAPED_UNICODE));
        self::assertSame(0, $this->rows('invoices'));
    }

    public function testCompanyWithoutEetIssuesReceiptWithoutSale(): void
    {
        $this->db->pdo()->prepare('UPDATE eet_settings SET enabled = 0 WHERE supplier_id = ?')->execute([$this->supplierId]);
        $response = $this->post($this->cashBody(), 'rcpt-noeet-001');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $json = $this->json($response);
        self::assertSame('inactive', $json['eet']['decision']);
        self::assertNull($json['eet']['record']);
        self::assertSame(0, $this->rows('eet_records'));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('invoice_payments'));

        $card = $this->post(['channel' => 'card_terminal'] + $this->cashBody(withReceived: false), 'rcpt-noeet-002');
        self::assertSame(201, $card->getStatusCode(), (string) $card->getBody());
        self::assertSame('inactive', $this->json($card)['eet']['decision']);
        self::assertSame(0, $this->rows('eet_records'));
        self::assertSame(2, $this->rows('invoice_payments'));
        self::assertSame(2, $this->rows('payment_events'));

        $history = $this->container->get(EetPaymentHistoryAction::class);
        $request = $this->request('GET');
        $list = $history->list($request, new Psr7Response());
        self::assertSame(200, $list->getStatusCode());
        $items = $this->json($list)['items'];
        self::assertEqualsCanonicalizing(['cash', 'card_terminal'], array_column($items, 'channel'));
        self::assertSame([null, null], array_column($items, 'eet'));
        self::assertSame(['inactive', 'inactive'], array_column($items, 'eet_decision'));
        $summary = $history->summary($request, new Psr7Response());
        self::assertSame(200, $summary->getStatusCode());
        self::assertEquals([['currency' => 'CZK', 'count' => 2, 'total' => '596.00']], $this->json($summary)['totals']);

        $this->container->get(CashDocumentService::class)->reverse(
            $this->supplierId, $json['cash_document']['id'], ['reason' => 'Storno chybného příjmu', 'entry_date' => '2026-11-02'], $this->userId,
        );
        self::assertSame(['card_terminal'], array_column($this->json($history->list($request, new Psr7Response()))['items'], 'channel'));
    }

    public function testForeignDeviceIsNotFoundAndWritesNothing(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO eet_units (supplier_id, unit_number, name, kind, valid_from) VALUES (?, 12, 'Cizí', 'premises', '2026-01-01')")
            ->execute([$this->otherSupplierId]);
        $pdo->prepare("INSERT INTO eet_devices (supplier_id, unit_id, code, name) VALUES (?, ?, ?, 'Cizí')")
            ->execute([$this->otherSupplierId, (int) $pdo->lastInsertId(), 'X' . substr(bin2hex(random_bytes(6)), 0, 10)]);
        $foreignDevice = (int) $pdo->lastInsertId();

        $response = $this->post(['device_id' => $foreignDevice] + $this->cashBody(), 'rcpt-foreign-1');
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('device_not_found', $this->json($response)['error']['code']);
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('quick_receipts'));
    }

    /** Nad limit zjednodušeného dokladu bez odběratele: 422, žádný zápis ani spálené číslo. */
    public function testOverSimplifiedLimitWithoutClientRequiresClient(): void
    {
        $body = ['channel' => 'card_terminal', 'items' => [['description' => 'Kolo', 'quantity' => 1, 'unit_price' => '12100', 'vat_rate' => 21]]];
        $response = $this->post($body, 'rcpt-limit-001');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('client_required', $this->json($response)['error']['code']);
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('quick_receipts'));

        $clientId = $this->client();
        $ok = $this->post(['client_id' => $clientId] + $body, 'rcpt-limit-002');
        self::assertSame(201, $ok->getStatusCode(), (string) $ok->getBody());
        $json = $this->json($ok);
        self::assertFalse($json['invoice']['is_simplified'], 'S odběratelem běžný daňový doklad.');
        self::assertSame($clientId, (int) $this->scalar('SELECT client_id FROM invoices WHERE id = ?', [(int) $json['invoice']['id']]));
    }

    /** Neplátce zjednodušený daňový doklad nevystavuje, limit § 30 ho nad 10 000 Kč nezastaví. */
    public function testNonVatPayerReceiptWithoutClientOverSimplifiedLimit(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE eet_settings SET enabled = 0 WHERE supplier_id = ?')->execute([$this->supplierId]);
        $pdo->prepare(
            "INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer, is_identified)
             VALUES (?, '1900-01-01', 0, 0)
             ON DUPLICATE KEY UPDATE is_vat_payer = 0, is_identified = 0"
        )->execute([$this->supplierId]);
        $pdo->prepare('UPDATE supplier SET is_vat_payer = 0 WHERE id = ?')->execute([$this->supplierId]);

        $body = ['channel' => 'cash', 'items' => [['description' => 'Kolo', 'quantity' => 1, 'unit_price' => '12000', 'vat_rate' => 0]]];
        $response = $this->post($body, 'rcpt-nonpayer-1');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $invoice = $this->row('SELECT * FROM invoices WHERE id = ?', [(int) $this->json($response)['invoice']['id']]);
        self::assertSame('12000.00', $invoice['total_with_vat']);
        self::assertSame('paid', $invoice['status']);
        self::assertSame('1', (string) $this->scalar('SELECT is_walk_in FROM clients WHERE id = ?', [(int) $invoice['client_id']]));
    }

    public function testUserWithoutEetPermissionIsRejectedWhenCompanyRecords(): void
    {
        try {
            $this->container->get(QuickReceiptService::class)->create($this->supplierId, $this->userId, 'rcpt-perm-0001', $this->cashBody(), false);
            self::fail('Účtenka s EET prošla bez oprávnění eet.accept_payment.');
        } catch (QuickReceiptException $e) {
            self::assertSame(403, $e->httpStatus);
        }
        self::assertSame(0, $this->rows('invoices'));
    }

    public function testQrReceiptCancelsAndChangesMethodOnSameInvoice(): void
    {
        $this->db->pdo()->prepare("UPDATE currencies SET account_number = '1000000005', bank_code = '0100' WHERE id = ?")
            ->execute([$this->currencyId]);
        $body = ['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false);
        $prepared = $this->post($body, 'rcpt-qr-mobile');
        self::assertSame(201, $prepared->getStatusCode(), (string) $prepared->getBody());
        $created = $this->json($prepared);
        self::assertSame('issued', $created['states']['document']);
        self::assertSame('initiated', $created['payment']['intent']['status']);
        self::assertSame('298.00', $created['payment']['intent']['qr']['amount']);
        self::assertStringStartsWith('SPD*1.0*', $created['payment']['intent']['qr']['spd']);
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(0, $this->rows('eet_records'));

        $replay = $this->post($body, 'rcpt-qr-mobile');
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getBody());
        self::assertSame($created['payment']['intent']['public_id'], $this->json($replay)['payment']['intent']['public_id']);

        $cash = ['resume_receipt_id' => $created['receipt_id']] + $this->cashBody();
        $blocked = $this->post($cash, 'rcpt-qr-switch');
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('receipt_qr_active', $this->json($blocked)['error']['code']);

        $this->container->get(\MyInvoice\Service\Eet\EetPaymentCommand::class)
            ->cancelIntent($this->supplierId, $this->userId, $created['payment']['intent']['public_id']);
        self::assertSame('issued', $this->scalar('SELECT status FROM invoices WHERE supplier_id = ?', [$this->supplierId]));
        $paid = $this->post($cash, 'rcpt-qr-switch');
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $out = $this->json($paid);
        self::assertSame($created['receipt_id'], $out['receipt_id']);
        self::assertSame($created['invoice']['id'], $out['invoice']['id']);
        self::assertSame('paid', $out['states']['document']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(200, $this->post($cash, 'rcpt-qr-switch')->getStatusCode());
        self::assertSame(409, $this->post($cash, 'rcpt-qr-switch-again')->getStatusCode());
    }

    public function testQrReceiptConfirmationKeepsBankSettlementPending(): void
    {
        $this->db->pdo()->prepare("UPDATE currencies SET account_number = '1000000005', bank_code = '0100' WHERE id = ?")
            ->execute([$this->currencyId]);
        $body = ['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false);
        $prepared = $this->post($body, 'rcpt-qr-ordered');
        self::assertSame(201, $prepared->getStatusCode(), (string) $prepared->getBody());
        $created = $this->json($prepared);
        $command = $this->container->get(\MyInvoice\Service\Eet\EetPaymentCommand::class);
        $publicId = $created['payment']['intent']['public_id'];
        $confirmed = $command->confirmIntent($this->supplierId, $this->userId, $publicId, 'rcpt-qr-confirm', []);
        self::assertSame('operator_confirmed', $confirmed['payment_order_status']);
        self::assertSame('pending', $confirmed['bank_verification_status']);
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('eet_records'));
        $paid = $this->post(['resume_receipt_id' => $created['receipt_id']] + $this->cashBody(), 'rcpt-qr-can-not-switch');
        self::assertSame(409, $paid->getStatusCode(), (string) $paid->getBody());
        self::assertSame(1, $this->rows('eet_records'));
    }

    public function testMobileQrCapabilitiesRequireUsableDefaultCzkAccount(): void
    {
        $pdo = $this->db->pdo();
        self::assertSame(['cash', 'card_terminal', 'stored_value'], $this->capabilities()['mobile_receipt_channels']);
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, account_number, bank_code)
                        VALUES (?, 'EUR', 'EUR', 'EUR', 'Euro', 'Euro', '1000000005', '0100')")
            ->execute([$this->supplierId]);
        self::assertNotContains('qr_in_person', $this->capabilities()['mobile_receipt_channels']);

        $pdo->prepare("UPDATE currencies SET iban = 'invalid' WHERE id = ?")->execute([$this->currencyId]);
        self::assertNotContains('qr_in_person', $this->capabilities()['mobile_receipt_channels']);
        $this->setQrBankAccount();
        $capabilities = $this->capabilities();
        self::assertContains('qr_in_person', $capabilities['mobile_receipt_channels']);
        self::assertTrue($capabilities['mobile_receipt_cancel']);

        $pdo->prepare('UPDATE currencies SET account_number = NULL, bank_code = NULL, iban = NULL WHERE id = ?')->execute([$this->currencyId]);
        $response = $this->post(['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false), 'qr-without-bank');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('qr_bank_account_missing', $this->json($response)['error']['code']);
        self::assertSame(0, $this->rows('quick_receipts'));
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('payment_events'));
        $this->setQrBankAccount();
        self::assertSame(201, $this->post(['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false), 'qr-without-bank')->getStatusCode());
    }

    public function testAbandoningQrCancelsOriginalNumberOnceAndRemovesItFromOpenInvoices(): void
    {
        $created = $this->prepareQrReceipt();
        $receiptId = $created['receipt_id'];
        $invoiceId = $created['invoice']['id'];
        $pdo = $this->db->pdo();
        $filters = ['supplier_id' => $this->supplierId, 'unpaid_only' => true];
        $invoices = $this->container->get(InvoiceRepository::class);
        self::assertNotEmpty($invoices->listGroupedByMonth($filters, 1, 25)['data']);

        $pdo->prepare('UPDATE currencies SET account_number = NULL, bank_code = NULL WHERE id = ?')->execute([$this->currencyId]);
        self::assertNotContains('qr_in_person', $this->capabilities()['mobile_receipt_channels']);
        self::assertTrue($this->capabilities()['mobile_receipt_cancel']);
        $first = $this->cancelReceipt($receiptId, 'cancel-qr-first');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $expected = ['receipt_id' => $receiptId, 'invoice_id' => $invoiceId, 'invoice_status' => 'cancelled', 'payment_order_status' => 'cancelled'];
        self::assertSame($expected, $this->json($first));
        self::assertSame($expected, $this->json($this->cancelReceipt($receiptId, 'cancel-qr-first')));
        self::assertSame($expected, $this->json($this->cancelReceipt($receiptId, 'cancel-qr-retry')));
        $invoice = $this->row('SELECT status, varsymbol, cancelled_at FROM invoices WHERE id = ?', [$invoiceId]);
        self::assertSame('cancelled', $invoice['status']);
        self::assertSame($created['invoice']['number'], $invoice['varsymbol']);
        self::assertNotNull($invoice['cancelled_at']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM invoices WHERE parent_invoice_id = ? AND invoice_type = 'cancellation'", [$invoiceId]));
        self::assertSame('cancelled', $this->scalar('SELECT payment_order_status FROM payment_events WHERE invoice_id = ?', [$invoiceId]));
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(0, $this->rows('eet_records'));
        self::assertSame([], $invoices->listGroupedByMonth($filters, 1, 25)['data']);

        $replay = $this->post(['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false), 'qr-fixture-0001');
        self::assertSame('cancelled', $this->json($replay)['states']['document']);
        self::assertArrayNotHasKey('qr', $this->json($replay)['payment']['intent']);
        $second = $this->prepareQrReceipt('qr-fixture-0002');
        self::assertNotSame($created['invoice']['number'], $second['invoice']['number']);
        $conflict = $this->cancelReceipt($second['receipt_id'], 'cancel-qr-first');
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame('idempotency_conflict', $this->json($conflict)['error']['code']);
        self::assertSame('initiated', $this->scalar('SELECT payment_order_status FROM payment_events WHERE invoice_id = ?', [$second['invoice']['id']]));
    }

    public function testAbandoningQrRejectsConfirmedIntentAndPartiallyPaidInvoice(): void
    {
        $confirmed = $this->prepareQrReceipt();
        $command = $this->container->get(EetPaymentCommand::class);
        $command->confirmIntent($this->supplierId, $this->userId, $confirmed['payment']['intent']['public_id'], 'cancel-test-confirm', []);
        $response = $this->cancelReceipt($confirmed['receipt_id'], 'paid-qr-confirmed');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('receipt_already_paid', $this->json($response)['error']['code']);
        self::assertSame(1, $this->rows('eet_records'));

        $partial = $this->prepareQrReceipt('qr-fixture-partial');
        $this->container->get(InvoicePaymentService::class)->recordPayment($partial['invoice']['id'], 1.0, '2026-11-02');
        $response = $this->cancelReceipt($partial['receipt_id'], 'paid-qr-partial');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('receipt_already_paid', $this->json($response)['error']['code']);
        self::assertSame('issued', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$partial['invoice']['id']]));
        self::assertSame('initiated', $this->scalar('SELECT payment_order_status FROM payment_events WHERE invoice_id = ?', [$partial['invoice']['id']]));
    }

    public function testAbandoningQrReversesAnAutomaticallyPostedInvoice(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', auto_post_invoices = 1 WHERE id = ?")->execute([$this->supplierId]);
        $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $created = $this->prepareQrReceipt();
        $invoiceId = $created['invoice']['id'];
        $posting = $this->row("SELECT id, reversed_by FROM journal_entries WHERE source_type = 'invoice' AND source_id = ? AND posted_at IS NOT NULL", [$invoiceId]);
        self::assertArrayHasKey('id', $posting);
        self::assertNull($posting['reversed_by']);
        $response = $this->cancelReceipt($created['receipt_id'], 'cancel-qr-posted');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertGreaterThan(0, (int) $this->scalar('SELECT reversed_by FROM journal_entries WHERE id = ?', [$posting['id']]));
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(0, $this->rows('eet_records'));
    }

    public function testAbandoningQrReturnsTheStockIssuedForTheReceipt(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouse = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'QR-TEST', 'name' => 'Syntetický sklad', 'is_default' => true, 'is_active' => true,
        ]);
        $item = $this->container->get(StockItemRepository::class)->insert($this->supplierId, [
            'sku' => 'QR-TEST', 'name' => 'Syntetické zboží', 'item_type' => 'goods', 'unit' => 'ks', 'is_active' => true,
        ]);
        $documents = $this->container->get(StockDocumentService::class);
        $source = $documents->create($this->supplierId, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
            'description' => 'Syntetický příjem na sklad',
            'lines' => [['stock_item_id' => $item, 'qty' => '10.000', 'unit_cost' => '20.000000']],
        ], $this->userId);
        $documents->post($this->supplierId, (int) $source['id'], $this->userId);
        $this->setQrBankAccount();
        $prepared = $this->post(['channel' => 'qr_in_person', 'items' => [[
            'stock_item_id' => $item, 'quantity' => 4, 'unit_price' => '100', 'vat_rate' => 21,
        ]]], 'qr-fixture-stock');
        self::assertSame(201, $prepared->getStatusCode(), (string) $prepared->getBody());
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(6000, $levels->current($this->supplierId, $warehouse, $item)['qtyT']);
        $receiptId = $this->json($prepared)['receipt_id'];
        $cancelled = $this->cancelReceipt($receiptId, 'cancel-qr-stock');
        self::assertSame(200, $cancelled->getStatusCode(), (string) $cancelled->getBody());
        self::assertSame(200, $this->cancelReceipt($receiptId, 'cancel-qr-stock')->getStatusCode());
        self::assertSame(10000, $levels->current($this->supplierId, $warehouse, $item)['qtyT']);
    }

    public function testAbandoningQrRejectsClosedPeriodAndOtherChannel(): void
    {
        $cash = $this->json($this->post($this->cashBody(), 'cancel-cash-reject'));
        $created = $this->prepareQrReceipt();
        $response = $this->cancelReceipt($cash['receipt_id'], 'cannot-cancel-cash');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('receipt_channel_not_cancellable', $this->json($response)['error']['code']);

        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $period = $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $pdo->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$period]);
        $response = $this->cancelReceipt($created['receipt_id'], 'cancel-qr-closed-period');
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('period_closed', $this->json($response)['error']['code']);
        self::assertSame('issued', $this->scalar('SELECT status FROM invoices WHERE id = ?', [$created['invoice']['id']]));
        self::assertSame('initiated', $this->scalar('SELECT payment_order_status FROM payment_events WHERE invoice_id = ?', [$created['invoice']['id']]));
    }

    public function testAbandoningQrRequiresIdempotencyKeyAndRespectsFirmAndRole(): void
    {
        $created = $this->prepareQrReceipt();
        $receiptId = $created['receipt_id'];
        $response = $this->cancelReceipt($receiptId, '');
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('idempotency_key_required', $this->json($response)['error']['code']);

        $action = $this->container->get(CancelQuickReceiptAction::class);
        $request = $this->request('POST', headers: ['Idempotency-Key' => 'cancel-qr-scope']);
        $outsideFirm = $request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame(404, $action($outsideFirm, new Psr7Response(), ['id' => (string) $receiptId])->getStatusCode());
        $client = $request->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'client']);
        self::assertSame(403, $action($client, new Psr7Response(), ['id' => (string) $receiptId])->getStatusCode());
        self::assertSame('initiated', $this->scalar('SELECT payment_order_status FROM payment_events WHERE invoice_id = ?', [$created['invoice']['id']]));
    }

    public function testActualCardPaymentSurvivesDocumentFailureAndCanBeAttachedOnce(): void
    {
        $body = ['channel' => 'card_terminal', 'payment_received' => true, 'confirmed_amount' => '12100',
            'received_at' => '2026-11-02T09:55:00+01:00',
            'items' => [['description' => 'Kolo', 'quantity' => 1, 'unit_price' => '12100', 'vat_rate' => 21]]];
        $paid = $this->post($body, 'rcpt-confirmed-paid');
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $pending = $this->json($paid);
        self::assertNull($pending['invoice']);
        self::assertSame('action_required', $pending['states']['document']);
        self::assertSame('client_required', $pending['document_issue']['code']);
        self::assertSame('12100.00', $pending['payment']['amount']);
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(0, $this->rows('invoices'));
        self::assertStringStartsWith('2026-11-02 09:55:00', (string) $this->scalar('SELECT sale_at FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));

        $replay = $this->post($body, 'rcpt-confirmed-paid');
        self::assertSame(200, $replay->getStatusCode());
        self::assertSame($pending['receipt_id'], $this->json($replay)['receipt_id']);
        self::assertSame(409, $this->post(['confirmed_amount' => '12101'] + $body, 'rcpt-confirmed-paid')->getStatusCode());

        $completion = ['resume_receipt_id' => $pending['receipt_id'], 'client_id' => $this->client(),
            'channel' => $body['channel'], 'items' => $body['items']];
        $completed = $this->post($completion, 'rcpt-confirmed-doc');
        self::assertSame(201, $completed->getStatusCode(), (string) $completed->getBody());
        self::assertSame('paid', $this->json($completed)['invoice']['status']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(200, $this->post($completion, 'rcpt-confirmed-doc')->getStatusCode());
        self::assertSame(409, $this->post($completion, 'rcpt-confirmed-doc-2')->getStatusCode());
    }

    public function testDocumentRollbackKeepsSearchableItemsOnExistingReceipts(): void
    {
        $prior = $this->post($this->cashBody(), 'rcpt-index-baseline');
        self::assertSame(201, $prior->getStatusCode(), (string) $prior->getBody());
        $original = $this->json($prior);
        $paid = $this->post(['channel' => 'card_terminal', 'payment_received' => true, 'confirmed_amount' => '12100',
            'received_at' => '2026-11-02T09:55:00+01:00',
            'items' => [['description' => 'Rollbackmarker', 'quantity' => 1, 'unit_price' => '12100', 'vat_rate' => 21]]],
            'rcpt-index-rollback');
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        self::assertSame('action_required', $this->json($paid)['states']['document']);
        $search = 'SELECT ii.invoice_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
            WHERE i.supplier_id = ? AND MATCH(ii.description) AGAINST (? IN BOOLEAN MODE)';
        self::assertSame($original['invoice']['id'], (int) $this->scalar($search, [$this->supplierId, '+Koláč']));
        self::assertFalse($this->scalar($search, [$this->supplierId, '+Rollbackmarker']));
    }

    public function testKnownPaymentAfterQrCancellationCanBeRecoveredOnOriginalInvoice(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare("UPDATE currencies SET account_number = '1000000005', bank_code = '0100' WHERE id = ?")
            ->execute([$this->currencyId]);
        $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'open')")->execute([$this->supplierId]);
        $first = $this->post(['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false), 'rcpt-qr-recovery');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        $original = $this->json($first);
        $this->container->get(\MyInvoice\Service\Eet\EetPaymentCommand::class)
            ->cancelIntent($this->supplierId, $this->userId, $original['payment']['intent']['public_id']);

        $locks = $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class);
        $pdo->prepare("UPDATE accounting_periods SET status = 'closed' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $locks->reset();
        $resume = ['resume_receipt_id' => $original['receipt_id']] + $this->cashBody();
        $asserted = [
            'payment_received' => true, 'confirmed_amount' => '298.00',
            'received_at' => '2026-11-02T09:50:00+01:00', 'staff_cash_tip' => '15.00',
        ] + $resume;
        $payment = $this->post($asserted, 'rcpt-qr-cash-pending');
        self::assertSame(201, $payment->getStatusCode(), (string) $payment->getBody());
        $pending = $this->json($payment);
        self::assertSame($original['receipt_id'], $pending['receipt_id']);
        self::assertSame('period_closed', $pending['document_issue']['code']);
        self::assertSame('15.00', $pending['payment']['staff_cash_tip']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('eet_records'));

        $pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $locks->reset();
        $completion = $this->post($resume, 'rcpt-qr-cash-complete');
        self::assertSame(201, $completion->getStatusCode(), (string) $completion->getBody());
        self::assertSame($original['invoice']['id'], $this->json($completion)['invoice']['id']);
        self::assertSame('15.00', $this->json($completion)['payment']['staff_cash_tip']);
        self::assertSame('15.00', $this->scalar('SELECT SUM(staff_cash_tip) FROM quick_receipts WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(2, $this->rows('payment_events'), 'Zrušený QR záměr a jedna skutečná platba.');
    }

    public function testActualCashPaymentKeepsOriginalTimeAndSurvivesClosedPeriod(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $this->db->pdo()->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'closed')")->execute([$this->supplierId]);
        $body = $this->cashBody();
        $closed = $this->post($body, 'rcpt-legacy-closed');
        self::assertSame(409, $closed->getStatusCode(), (string) $closed->getBody());
        self::assertSame(0, $this->rows('eet_records'));
        $confirmed = ['payment_received' => true, 'confirmed_amount' => '298.00', 'received_at' => '2026-11-02T09:50:00+01:00'] + $body;
        $payment = $this->post($confirmed, 'rcpt-actual-closed');
        self::assertSame(201, $payment->getStatusCode(), (string) $payment->getBody());
        $pending = $this->json($payment);
        self::assertSame('period_closed', $pending['document_issue']['code']);
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(200, $this->post($confirmed, 'rcpt-actual-closed')->getStatusCode());

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class)->reset();
        $done = $this->post(['resume_receipt_id' => $pending['receipt_id']] + $body, 'rcpt-actual-closed-doc');
        self::assertSame(201, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame('paid', $this->json($done)['states']['document']);
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertStringStartsWith('2026-11-02 09:50:00', (string) $this->scalar('SELECT sale_at FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));
    }

    public function testCashTipStaysOnTheOriginalPaymentDuringDocumentRecovery(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'closed')")->execute([$this->supplierId]);
        $body = $this->cashBody();
        $confirmed = [
            'payment_received' => true,
            'confirmed_amount' => '298.00',
            'received_at' => '2026-11-02T09:50:00+01:00',
            'staff_cash_tip' => '25.00',
        ] + $body;
        $response = $this->post($confirmed, 'rcpt-tip-pending');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $pending = $this->json($response);
        self::assertSame('action_required', $pending['states']['document']);
        self::assertSame('25.00', $pending['payment']['staff_cash_tip']);
        self::assertSame('202.00', $pending['payment']['change_amount']);

        $pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class)->reset();
        $resume = ['resume_receipt_id' => $pending['receipt_id']];
        self::assertSame(409, $this->post(['staff_cash_tip' => '26.00'] + $resume + $confirmed, 'rcpt-tip-changed')->getStatusCode());
        self::assertSame(409, $this->post(['received_amount' => '501.00'] + $resume + $confirmed, 'rcpt-cash-changed')->getStatusCode());

        $response = $this->post($resume + $this->cashBody(withReceived: false), 'rcpt-tip-complete');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $done = $this->json($response);
        self::assertSame('paid', $done['states']['document']);
        self::assertSame('500.00', $done['payment']['received_amount']);
        self::assertSame('202.00', $done['payment']['change_amount']);
        self::assertSame('25.00', $done['payment']['staff_cash_tip']);
        self::assertSame('25.00', $this->scalar('SELECT SUM(staff_cash_tip) FROM quick_receipts WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
    }

    public function testActualPaymentKeepsVoucherTopupWhileTheDocumentIsBlocked(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $this->db->pdo()->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'closed')")->execute([$this->supplierId]);
        $this->db->pdo()->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit, eet_item_kind)
            VALUES (?, 'VOUCHER', 'Dárkový kredit', 'ks', 'stored_value')")->execute([$this->supplierId]);
        $stockItemId = (int) $this->db->pdo()->lastInsertId();
        $body = [
            'channel' => 'card_terminal', 'payment_received' => true, 'confirmed_amount' => '621.00',
            'received_at' => '2026-11-02T09:50:00+01:00',
            'items' => [
                ['stock_item_id' => $stockItemId, 'quantity' => 1, 'unit_price' => '500', 'vat_rate' => 0, 'prices_include_vat' => false],
                ['description' => 'Káva', 'quantity' => 1, 'unit_price' => '100', 'vat_rate' => 21, 'prices_include_vat' => false],
            ],
        ];
        $this->db->pdo()->prepare("INSERT INTO stock_items (supplier_id, sku, name, unit, eet_item_kind)
            VALUES (?, 'OTHER-VOUCHER', 'Cizí kredit', 'ks', 'stored_value')")->execute([$this->otherSupplierId]);
        $foreign = $body;
        $foreign['items'][0]['stock_item_id'] = (int) $this->db->pdo()->lastInsertId();
        $rejected = $this->post($foreign, 'rcpt-closed-foreign');
        self::assertSame(422, $rejected->getStatusCode(), (string) $rejected->getBody());
        self::assertSame(0, $this->rows('payment_events'));

        $response = $this->post($body, 'rcpt-closed-topup');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('period_closed', $this->json($response)['document_issue']['code']);
        self::assertSame(0, $this->rows('invoices'));
        $record = $this->row('SELECT total_amount, credit_topup_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]);
        self::assertSame(['621.00', '500.00'], [$record['total_amount'], $record['credit_topup_amount']]);
    }

    public function testMissingIdempotencyKeyIsRejected(): void
    {
        $response = $this->post($this->cashBody(), null);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->rows('invoices'));
    }

    /** Veřejná účtenka: data bez interních údajů, v DB jen otisk tokenu. */
    public function testPublicReceiptShowsReceiptWithoutInternalDataAndStoresOnlyHash(): void
    {
        $json = $this->json($this->post(['note' => 'Interní poznámka obsluhy XYZ'] + $this->cashBody(), 'rcpt-public-01'));
        $token = $this->tokenFrom((string) $json['public_receipt_url']);

        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM receipt_links WHERE supplier_id = ? AND token_hash = ?', [$this->supplierId, hash('sha256', $token)]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM receipt_links WHERE token_hash = ?', [$token]), 'Token se neukládá v plaintextu.');

        $response = $this->container->get(PublicReceiptAction::class)->show($this->publicRequest(), new Psr7Response(), ['token' => $token]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = (string) $response->getBody();
        $data = $this->json($response);
        self::assertSame($json['invoice']['number'], $data['receipt']['number']);
        self::assertTrue($data['receipt']['is_simplified']);
        self::assertCount(2, $data['receipt']['items']);
        self::assertCount(2, $data['receipt']['vat_breakdown']);
        self::assertNull($data['client'], 'Koncový zákazník se nezobrazuje.');
        self::assertSame('CZ00000019', $data['eet'][0]['eic']);
        self::assertSame(11, $data['eet'][0]['premises']);
        self::assertTrue($data['eet'][0]['playground']);
        self::assertSame('TEST-POK-0001-ff', $data['eet'][0]['pok']);
        self::assertStringNotContainsString('Interní poznámka', $body);
        foreach (['created_by', 'issued_by', 'user_id', 'supplier_id', 'client_id', 'public_token', 'token_hash', 'note_below_items'] as $internal) {
            self::assertStringNotContainsString('"' . $internal . '"', $body, $internal);
        }
    }

    public function testPublicReceiptExpiresAndCanBeRevoked(): void
    {
        $json = $this->json($this->post($this->cashBody(), 'rcpt-expire-01'));
        $token = $this->tokenFrom((string) $json['public_receipt_url']);
        $invoiceId = (int) $json['invoice']['id'];
        $show = fn (string $t): int => $this->container->get(PublicReceiptAction::class)
            ->show($this->publicRequest(), new Psr7Response(), ['token' => $t])->getStatusCode();

        self::assertSame(200, $show($token));
        self::assertSame(404, $show(bin2hex(random_bytes(32))), 'Cizí token.');

        $this->clock->modify('+91 days');
        self::assertSame(404, $show($token), 'Prošlý odkaz.');
        $this->clock->modify('-91 days');

        $create = $this->container->get(ReceiptLinkAction::class)->create($this->request('POST', ['ttl_days' => 7]), new Psr7Response(), ['id' => (string) $invoiceId]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $second = (string) $this->json($create)['token'];
        self::assertSame(200, $show($second));

        $revoke = $this->container->get(ReceiptLinkAction::class)->revoke($this->request('DELETE'), new Psr7Response(), ['id' => (string) $invoiceId]);
        self::assertSame(2, $this->json($revoke)['revoked']);
        self::assertSame(404, $show($token));
        self::assertSame(404, $show($second));
    }

    /**
     * PDF dokladu i příjmového pokladního dokladu nese údaje EET jako účtenka pro zákazníka:
     * POK po potvrzení, štítek Playground jen u testovací evidence.
     */
    public function testInvoiceAndCashDocumentPdfShowEetData(): void
    {
        $this->enableInvoicePdfEet();
        $json = $this->json($this->post($this->cashBody(), 'rcpt-pdf-eet-01'));
        $invoiceId = (int) $json['invoice']['id'];
        $cashDocumentId = (int) $this->scalar('SELECT id FROM cash_documents WHERE supplier_id = ?', [$this->supplierId]);
        $device = (string) $this->scalar('SELECT code FROM eet_devices WHERE id = ?', [$this->deviceId]);
        $sequence = (string) $this->scalar('SELECT sequence_number FROM eet_records WHERE supplier_id = ?', [$this->supplierId]);
        $expected = [
            'kind' => 'sale', 'eic' => 'CZ00000019', 'premises' => 11, 'cash_register' => $device, 'sequence_number' => $sequence,
            'sale_at' => '2026-11-02T10:00:00+01:00', 'total_amount' => '298.00', 'pok' => 'TEST-POK-0001-ff',
            'confirmed' => true, 'playground' => true,
        ];

        self::assertSame([$expected], $this->cashPdfData($cashDocumentId)['eet']);
        $cashHtml = $this->cashDocumentHtml($cashDocumentId);
        foreach (['Evidence tržby (EET) · Testovací evidence (Playground)', 'CZ00000019', $device, $sequence, '02.11.2026 10:00:00', '298,00 CZK', 'TEST-POK-0001-ff'] as $text) {
            self::assertStringContainsString($text, $cashHtml);
        }
        self::assertStringNotContainsString('zatím není k dispozici', $cashHtml);
        self::assertStringStartsWith('%PDF', $this->container->get(CashDocumentPdfRenderer::class)->render($this->cashPdfData($cashDocumentId)));

        $html = $this->invoiceHtml($invoiceId);
        foreach (['Evidence tržby (EET)', 'Testovací evidence (Playground)', 'CZ00000019', $device, $sequence, '2. 11. 2026 10:00:00', '298,00 CZK', 'TEST-POK-0001-ff'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('zatím není k dispozici', $html);
        $en = $this->invoiceHtml($invoiceId, 'en');
        self::assertStringContainsString('Sales record (EET)', $en);
        self::assertStringContainsString('Nov 2, 2026 10:00:00', $en);

        // Odmítnutá oprava v produkci: bez POK a bez štítku Playground.
        $this->db->pdo()->prepare("UPDATE eet_records SET kind = 'correction', status = 'action_required', pok = NULL, environment = 'production' WHERE supplier_id = ?")
            ->execute([$this->supplierId]);
        self::assertSame(array_replace($expected, ['kind' => 'correction', 'pok' => null, 'confirmed' => false, 'playground' => false]), $this->cashPdfData($cashDocumentId)['eet'][0]);
        foreach ([$this->cashDocumentHtml($cashDocumentId), $this->invoiceHtml($invoiceId)] as $pending) {
            self::assertStringContainsString('Oprava evidované tržby (EET)', $pending);
            self::assertStringContainsString('Potvrzení finanční správou zatím není k dispozici.', $pending);
            self::assertStringNotContainsString('TEST-POK', $pending);
            self::assertStringNotContainsString('Playground', $pending);
        }
    }

    public function testInvoicePdfEetIsOptInAndStoredPdfFollowsTheSetting(): void
    {
        $receipt = $this->json($this->post($this->cashBody(), 'rcpt-pdf-eet-opt-in-01'));
        $invoiceId = (int) $receipt['invoice']['id'];
        self::assertStringNotContainsString('eet-table', $this->invoiceHtml($invoiceId));

        $settings = $this->container->get(EetSettingsService::class);
        self::assertFalse($settings->get($this->supplierId)['show_on_invoice_pdf']);
        $renderer = $this->container->get(InvoicePdfRenderer::class);
        $parser = new \Smalot\PdfParser\Parser();
        $path = $renderer->render($invoiceId);

        try {
            self::assertStringNotContainsString('TEST-POK-0001-ff', $parser->parseFile($path)->getText());

            self::assertTrue($settings->update($this->supplierId, ['show_on_invoice_pdf' => true], $this->userId)['show_on_invoice_pdf']);
            $path = $renderer->render($invoiceId);
            self::assertStringContainsString('TEST-POK-0001-ff', $parser->parseFile($path)->getText());

            self::assertFalse($settings->update($this->supplierId, ['show_on_invoice_pdf' => false], $this->userId)['show_on_invoice_pdf']);
            $path = $renderer->render($invoiceId);
            self::assertStringNotContainsString('TEST-POK-0001-ff', $parser->parseFile($path)->getText());
            self::assertStringContainsString('TEST-POK-0001-ff', $this->cashDocumentHtml((int) $receipt['cash_document']['id']));
        } finally {
            @unlink($path);
        }
    }

    public function testPdfWithoutEetRecordHasNoEetBlock(): void
    {
        $this->enableInvoicePdfEet();
        $this->db->pdo()->prepare('UPDATE eet_settings SET enabled = 0 WHERE supplier_id = ?')->execute([$this->supplierId]);
        $invoiceId = (int) $this->json($this->post($this->cashBody(), 'rcpt-pdf-noeet-01'))['invoice']['id'];
        $cashDocumentId = (int) $this->scalar('SELECT id FROM cash_documents WHERE supplier_id = ?', [$this->supplierId]);

        self::assertSame([], $this->cashPdfData($cashDocumentId)['eet']);
        self::assertStringNotContainsString('EET', $this->cashDocumentHtml($cashDocumentId));
        self::assertStringNotContainsString('eet-table', $this->invoiceHtml($invoiceId));
    }

    public function testCashReversalCorrectionAppearsOnInvoiceAndOriginalCashDocument(): void
    {
        $this->enableInvoicePdfEet();
        $receipt = $this->json($this->post($this->cashBody(), 'rcpt-pdf-reversal-01'));
        $invoiceId = (int) $receipt['invoice']['id'];
        $cashDocumentId = (int) $receipt['cash_document']['id'];
        $this->container->get(CashDocumentService::class)->reverse(
            $this->supplierId,
            $cashDocumentId,
            ['reason' => 'Storno chybného příjmu', 'entry_date' => '2026-11-02'],
            $this->userId,
        );

        foreach ([$this->cashDocumentHtml($cashDocumentId), $this->invoiceHtml($invoiceId)] as $html) {
            self::assertSame(1, substr_count($html, 'Oprava evidované tržby (EET)'));
            self::assertStringContainsString('-298,00 CZK', $html);
        }
    }

    public function testManualEetCorrectionAppearsOnOriginalDocumentsAndInvalidatesCachedInvoicePdf(): void
    {
        $this->enableInvoicePdfEet();
        $invoiceId = (int) $this->json($this->post($this->cashBody(), 'rcpt-pdf-manual-01'))['invoice']['id'];
        $cashDocumentId = (int) $this->scalar('SELECT id FROM cash_documents WHERE supplier_id = ?', [$this->supplierId]);
        $saleId = (int) $this->scalar("SELECT id FROM eet_records WHERE supplier_id = ? AND kind = 'sale'", [$this->supplierId]);
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE eet_records SET updated_at = NOW(6) - INTERVAL 1 MINUTE WHERE id = ?')->execute([$saleId]);
        $renderer = $this->container->get(InvoicePdfRenderer::class);
        $path = $renderer->render($invoiceId);

        try {
            $first = sha1_file($path);
            $this->container->get(EetCorrectionService::class)->create(
                $this->supplierId,
                $this->userId,
                $saleId,
                'rcpt-pdf-correction-01',
                ['amount' => '100.00', 'reason' => 'wrong_data'],
            );
            $pdo->prepare('UPDATE eet_records SET updated_at = NOW(6) + INTERVAL 2 SECOND WHERE corrects_record_id = ?')->execute([$saleId]);

            foreach ([$this->cashDocumentHtml($cashDocumentId), $this->invoiceHtml($invoiceId)] as $html) {
                self::assertStringContainsString('Oprava evidované tržby (EET)', $html);
                self::assertStringContainsString('-100,00 CZK', $html);
            }
            $path = $renderer->render($invoiceId);
            self::assertNotSame($first, sha1_file($path));
            self::assertStringContainsString('Oprava evidované tržby (EET)', (new \Smalot\PdfParser\Parser())->parseFile($path)->getText());
        } finally {
            @unlink($path);
        }
    }

    /** Uložené PDF faktury neplatí, když se tržba mezitím změnila (POK z fronty, oprava). */
    public function testCachedInvoicePdfIsRenderedAgainAfterEetRecordChange(): void
    {
        $this->enableInvoicePdfEet();
        $invoiceId = (int) $this->json($this->post($this->cashBody(), 'rcpt-pdf-cache-01'))['invoice']['id'];
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE eet_settings SET invoice_pdf_visibility_changed_at = NOW(6) - INTERVAL 1 MINUTE WHERE supplier_id = ?')
            ->execute([$this->supplierId]);
        $pdo->prepare('UPDATE eet_records SET updated_at = NOW(6) - INTERVAL 1 MINUTE WHERE supplier_id = ?')->execute([$this->supplierId]);
        $renderer = $this->container->get(InvoicePdfRenderer::class);

        $path = $renderer->render($invoiceId);
        $first = (string) sha1_file($path);
        self::assertSame($first, sha1_file($renderer->render($invoiceId)), 'Beze změny tržby jde PDF z uložené kopie.');

        $pdo->prepare("UPDATE eet_records SET status = 'retry_wait', pok = NULL, updated_at = NOW(6) + INTERVAL 2 SECOND WHERE supplier_id = ?")
            ->execute([$this->supplierId]);
        $path = $renderer->render($invoiceId);
        self::assertNotSame($first, sha1_file($path));
        self::assertStringContainsString('zatím není k dispozici', (new \Smalot\PdfParser\Parser())->parseFile($path)->getText());
        @unlink($path);
    }

    public function testInvoicePdfGeneratedDuringEetUpdateIsNotReused(): void
    {
        $this->enableInvoicePdfEet();
        $invoiceId = (int) $this->json($this->post($this->cashBody(), 'rcpt-pdf-cache-race-01'))['invoice']['id'];
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE eet_records SET updated_at = NOW(6) - INTERVAL 1 MINUTE WHERE supplier_id = ?')->execute([$this->supplierId]);
        $renderer = $this->container->get(InvoicePdfRenderer::class);
        $twig = $this->createMock(\Twig\Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(function (string $name, array $context) use ($pdo): string {
            $pdo->prepare("UPDATE eet_records SET pok = 'TEST-POK-NEW', updated_at = NOW(6) - INTERVAL 1 SECOND WHERE supplier_id = ?")
                ->execute([$this->supplierId]);
            return '<html><body>' . $context['eet_records'][0]['pok'] . '</body></html>';
        });
        $twigProperty = new \ReflectionProperty(InvoicePdfRenderer::class, 'twig');
        $twigProperty->setValue($renderer, $twig);
        $path = $renderer->render($invoiceId);

        try {
            $parser = new \Smalot\PdfParser\Parser();
            self::assertStringContainsString('TEST-POK-0001-ff', $parser->parseFile($path)->getText());
            $twigProperty->setValue($renderer, null);
            $path = $renderer->render($invoiceId);
            self::assertStringContainsString('TEST-POK-NEW', $parser->parseFile($path)->getText());
        } finally {
            @unlink($path);
        }
    }

    private function enableInvoicePdfEet(): void
    {
        $this->container->get(EetSettingsService::class)->update(
            $this->supplierId,
            ['show_on_invoice_pdf' => true],
            $this->userId,
        );
    }

    public function testReceiptLinkRequiresPaidInvoice(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date, currency_id,
                                   total_without_vat, total_vat, total_with_vat, status, created_by)
             VALUES (?, ?, "invoice", ?, "2026-11-01", "2026-11-01", "2026-11-15", ?, 100, 0, 100, "issued", ?)'
        )->execute([$this->supplierId, (string) random_int(1000000, 9999999), $this->client(), $this->currencyId, $this->userId]);
        $invoiceId = (int) $pdo->lastInsertId();
        $response = $this->container->get(ReceiptLinkAction::class)->create($this->request('POST'), new Psr7Response(), ['id' => (string) $invoiceId]);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('receipt_not_paid', $this->json($response)['error']['code']);
    }

    /** Souhrn pro Domů: dnešní a měsíční tržby, poslední potvrzení, certifikát, fronta. */
    public function testEetSummaryCountsTodayAndMonth(): void
    {
        $this->post($this->cashBody(), 'rcpt-sum-00001');
        $this->clock->modify('-1 day');
        $this->post(['channel' => 'card_terminal'] + $this->cashBody(withReceived: false), 'rcpt-sum-00002');
        $this->clock->modify('+1 day');

        $response = $this->container->get(EetRecordAction::class)->summary($this->request('GET'), new Psr7Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $json = $this->json($response);
        self::assertSame('2026-11-02', $json['date']);
        self::assertSame(1, $json['today']['count']);
        self::assertSame('298.00', $json['today']['confirmed_total']);
        self::assertSame(2, $json['month']['count']);
        self::assertSame('596.00', $json['month']['confirmed_total']);
        self::assertSame(0, $json['month']['waiting']);
        self::assertSame('playground', $json['environment']);
        self::assertTrue($json['active']);
        self::assertNotNull($json['last_confirmed_at']);
        self::assertSame(0, $json['queue']['open_total']);

        $bad = $this->container->get(EetRecordAction::class)->summary($this->request('GET', [], [], ['date' => '2026-02-31']), new Psr7Response());
        self::assertSame(422, $bad->getStatusCode());
    }

    public function testPosPartialCashReturnCreatesOneCreditNoteCashExpenseAndNegativeSale(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);
        $sale = $this->json($this->post($this->cashBody(), 'pos-return-sale-cash'));
        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $sale['receipt_id']];
        $detail = $action->detail($this->request('GET'), new Psr7Response(), $args);
        $summary = $this->json($detail);
        self::assertTrue($summary['allow_return']);
        self::assertSame(['2.000', '1.000'], array_column($summary['items'], 'available_quantity'));

        $body = ['items' => [['id' => $summary['items'][0]['id'], 'quantity' => '1']], 'channel' => 'cash',
            'cash_register_id' => $this->registerId];
        $request = $this->request('POST', $body, ['Idempotency-Key' => 'pos-return-first-part']);
        $prepared = $action->prepare($request, new Psr7Response(), $args);
        self::assertSame(200, $prepared->getStatusCode(), (string) $prepared->getBody());
        $return = $this->json($prepared);
        self::assertSame('draft', $return['status']);
        self::assertSame('121.00', $return['amount']);
        self::assertSame($return, $this->json($action->prepare($request, new Psr7Response(), $args)));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));

        $changed = $request->withParsedBody(['items' => [['id' => $summary['items'][0]['id'], 'quantity' => '2']]] + $body);
        self::assertSame(409, $action->prepare($changed, new Psr7Response(), $args)->getStatusCode());
        $request = $this->request('POST', ['device_id' => $this->deviceId]);
        $complete = $action->complete($request, new Psr7Response(), $args + ['credit' => (string) $return['invoice_id']]);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        self::assertSame('paid', $this->json($complete)['status']);
        self::assertSame('-121.00', $this->scalar("SELECT total_amount FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame($this->deviceId, (int) $this->scalar("SELECT device_id FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame('121.00', $this->scalar("SELECT total_amount FROM cash_documents WHERE supplier_id = ? AND doc_type = 'out'", [$this->supplierId]));
        self::assertSame(200, $action->complete($request, new Psr7Response(), $args + ['credit' => (string) $return['invoice_id']])->getStatusCode());
        self::assertSame(2, $this->rows('cash_documents'));
        self::assertSame(2, $this->rows('eet_records'));

        $fresh = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        self::assertSame('1.000', $fresh['items'][0]['available_quantity']);
        $bad = $action->prepare($changed->withHeader('Idempotency-Key', 'pos-return-over-quantity'), new Psr7Response(), $args);
        self::assertSame(409, $bad->getStatusCode(), (string) $bad->getBody());
        self::assertSame('pos_return_quantity', $this->json($bad)['error']['code']);
        $list = $this->json($action->list($this->request('GET', query: ['device_id' => (string) $this->deviceId,
            'q' => (string) $sale['invoice']['number']]), new Psr7Response()));
        self::assertSame('121.00', $list['items'][0]['returned_amount']);

        $foreign = $this->request('GET')->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame(404, $action->detail($foreign, new Psr7Response(), $args)->getStatusCode());
    }

    public function testPosCardReturnIgnoresCardTransferAndAddsOnlyOneAccountingCorrection(): void
    {
        $sale = $this->json($this->post(['channel' => 'card_terminal'] + $this->cashBody(withReceived: false), 'pos-return-sale-card'));
        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $sale['receipt_id']];
        $detail = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        self::assertTrue($detail['allow_return']);
        $items = array_map(static fn (array $row): array => ['id' => $row['id'], 'quantity' => $row['quantity']], $detail['items']);
        $request = $this->request('POST', ['items' => $items, 'channel' => 'card_terminal'], ['Idempotency-Key' => 'pos-return-full-card']);
        $prepared = $action->prepare($request, new Psr7Response(), $args);
        self::assertSame(200, $prepared->getStatusCode(), (string) $prepared->getBody());
        $return = $this->json($prepared);
        self::assertSame('298.00', $return['amount']);
        $request = $this->request('POST', ['device_id' => $this->deviceId]);
        $args['credit'] = (string) $return['invoice_id'];
        $completed = $action->complete($request, new Psr7Response(), $args);
        self::assertSame(200, $completed->getStatusCode(), (string) $completed->getBody());
        self::assertSame('paid', $this->json($completed)['status']);
        self::assertSame('-298.00', $this->scalar("SELECT total_amount FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame(0, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('invoice_payments'));
    }

    public function testPosReturnsPreserveWholeCashRoundoffAcrossPartialAndExactTransfer(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET default_rounding_mode = 'auto', allow_refund_invoices = 1 WHERE id = ?")
            ->execute([$this->supplierId]);
        $sale = $this->json($this->post([
            'channel' => 'cash', 'items' => [
                ['description' => 'Položka A', 'quantity' => 1, 'unit_price' => '100.40', 'vat_rate' => 21, 'prices_include_vat' => true],
                ['description' => 'Položka B', 'quantity' => 1, 'unit_price' => '1.49', 'vat_rate' => 12, 'prices_include_vat' => true],
            ],
        ], 'pos-return-sale-rounding'));
        self::assertSame('102.00', $sale['payment']['amount']);
        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $sale['receipt_id']];
        $detail = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));

        $part = $this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1']],
            'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-return-mixed-first']);
        $this->assertPosRefundPaid($action, $args, $part, '100.40');

        $part = $this->request('POST', [
            'items' => [['id' => $detail['items'][1]['id'], 'quantity' => '1']],
            'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-return-mixed-last']);
        $this->clock->modify('+1 day');
        $this->assertPosRefundPaid($action, $args, $part, '1.60');
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame('-102.00', $this->scalar("SELECT SUM(amount_to_pay) FROM invoices WHERE supplier_id = ? AND invoice_type = 'credit_note'", [$this->supplierId]));
    }

    public function testPosPartialReturnRestoresOriginalStockAtOriginalCost(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouse = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'POS-TEST', 'name' => 'Syntetický sklad', 'is_default' => true, 'is_active' => true,
        ]);
        $item = $this->container->get(StockItemRepository::class)->insert($this->supplierId, [
            'sku' => 'POS-TEST', 'name' => 'Syntetické zboží', 'item_type' => 'goods', 'unit' => 'ks', 'is_active' => true,
        ]);
        $documents = $this->container->get(StockDocumentService::class);
        $source = $documents->create($this->supplierId, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
            'description' => 'Syntetický příjem na sklad',
            'lines' => [['stock_item_id' => $item, 'qty' => '10.000', 'unit_cost' => '20.000000']],
        ], $this->userId);
        $documents->post($this->supplierId, (int) $source['id'], $this->userId);
        $sale = $this->post(['channel' => 'cash', 'items' => [[
            'stock_item_id' => $item, 'quantity' => 4, 'unit_price' => '121', 'vat_rate' => 21, 'prices_include_vat' => true,
        ]]], 'pos-sale-stock-01');
        self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(6000, $levels->current($this->supplierId, $warehouse, $item)['qtyT']);

        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $this->json($sale)['receipt_id']];
        $detail = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        $this->assertPosRefundPaid($action, $args, $this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1.500']], 'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-return-stock-partial']), '181.50');
        $level = $levels->current($this->supplierId, $warehouse, $item);
        self::assertSame(7500, $level['qtyT']);
        self::assertSame(15000, $level['valueC']);
    }

    private function assertPosRefundPaid(PosReceiptReturnAction $action, array $args, ServerRequestInterface $request, string $amount): void
    {
        $prepared = $action->prepare($request, new Psr7Response(), $args);
        self::assertSame(200, $prepared->getStatusCode(), (string) $prepared->getBody());
        $return = $this->json($prepared);
        self::assertSame($amount, $return['amount']);
        $response = $action->complete($this->request('POST'), new Psr7Response(),
            $args + ['credit' => (string) $return['invoice_id']]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('paid', $this->json($response)['status']);
    }

    /** @return array<string,mixed> */
    private function cashBody(bool $withReceived = true): array
    {
        return [
            'channel' => 'cash',
            'items' => [
                ['description' => 'Káva', 'quantity' => 2, 'unit_price' => '121', 'vat_rate' => 21, 'prices_include_vat' => true],
                ['description' => 'Koláč', 'quantity' => 1, 'unit_price' => '56', 'vat_rate' => 12, 'prices_include_vat' => true],
            ],
        ] + ($withReceived ? ['received_amount' => '500'] : []);
    }

    /** @param array<string,mixed> $body */
    private function post(array $body, ?string $key): ResponseInterface
    {
        return $this->container->get(QuickReceiptAction::class)(
            $this->request('POST', $body, $key !== null ? ['Idempotency-Key' => $key] : []),
            new Psr7Response(),
        );
    }

    private function setQrBankAccount(): void
    {
        $this->db->pdo()->prepare("UPDATE currencies SET account_number = '1000000005', bank_code = '0100', iban = NULL WHERE id = ?")
            ->execute([$this->currencyId]);
    }

    /** @return array<string,mixed> */
    private function prepareQrReceipt(string $key = 'qr-fixture-0001'): array
    {
        $this->setQrBankAccount();
        $response = $this->post(['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false), $key);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    /** @return array<string,mixed> */
    private function capabilities(): array
    {
        $response = $this->container->get(EetCapabilitiesAction::class)($this->request('GET'), new Psr7Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        return $this->json($response);
    }

    private function cancelReceipt(int $receiptId, string $key): ResponseInterface
    {
        return $this->container->get(CancelQuickReceiptAction::class)(
            $this->request('POST', headers: ['Idempotency-Key' => $key]), new Psr7Response(), ['id' => (string) $receiptId],
        );
    }

    /** @return array<string,mixed> */
    private function cashPdfData(int $cashDocumentId): array
    {
        return $this->container->get(CashDocumentService::class)->pdfData($this->supplierId, $cashDocumentId);
    }

    private function cashDocumentHtml(int $cashDocumentId): string
    {
        $renderer = new class extends ReportPdfRendererBase {
            public function render(array $data): string
            {
                return $this->renderTemplate('cash_document.twig', $data);
            }
        };
        return $renderer->render($this->cashPdfData($cashDocumentId));
    }

    private function invoiceHtml(int $invoiceId, string $language = 'cs'): string
    {
        $invoice = $this->container->get(InvoiceRepository::class)->find($invoiceId);
        self::assertNotNull($invoice);
        return $this->container->get(InvoicePdfRenderer::class)->renderHtml(['language' => $language] + $invoice, includeCss: false);
    }

    private function supplier(string $name): int
    {
        $pdo = $this->db->pdo();
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $vat = (int) $pdo->query("SELECT id FROM vat_rates WHERE code = 'CZ-21' LIMIT 1")->fetchColumn();
        // Firma potřebuje výchozí měnu dřív, než může mít vlastní; dočasně cizí CZK, hned se přepíše.
        $anyCzk = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare(
            "INSERT INTO supplier (company_name, street, city, zip, country_id, email, ic, dic, is_vat_payer, default_currency_id, default_vat_rate_id, accounting_mode, stock_enabled)
             VALUES (?, 'Test 1', 'Praha', '11000', ?, ?, '00000019', 'CZ00000019', 1, ?, ?, 'tax_evidence', 0)"
        )->execute([$name, $country, uniqid('rcpt-') . '@example.com', $anyCzk, $vat]);
        $supplierId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, is_default) VALUES (?, 'CZK', 'CZK', 'Kč', 'Koruna', 'Koruna', 1)")
            ->execute([$supplierId]);
        $pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $supplierId]);
        return $supplierId;
    }

    private function client(): int
    {
        $pdo = $this->db->pdo();
        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $pdo->prepare(
            'INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer)
             VALUES (?, "Odběratel s.r.o.", "Test 1", "Praha", "11000", ?, "test@example.com", "cs", ?, 1)'
        )->execute([$this->supplierId, $country, $this->currencyId]);
        return (int) $pdo->lastInsertId();
    }

    private function tokenFrom(string $url): string
    {
        self::assertSame(1, preg_match('#/r/([a-f0-9]{64})$#', $url, $m), $url);
        return $m[1];
    }

    private function publicRequest(): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/api/public/receipt/x', ['HTTP_HOST' => 'localhost']);
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     * @param array<string,string> $query
     */
    private function request(string $method, array $body = [], array $headers = [], array $query = []): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/mobile/receipts')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withQueryParams($query);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $body !== [] ? $request->withParsedBody($body) : $request;
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        return (array) json_decode((string) $response->getBody(), true);
    }

    private function rows(string $table): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?", [$this->supplierId]);
    }

    /** @param list<mixed> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** @param list<mixed> $params @return array<string,mixed> */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (array) $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Smaže firmu; tabulky blokující cizím klíčem uklidí podle chyby 1451. */
    private static function deleteRows(PDO $pdo, string $table, int $supplierId, int $depth): void
    {
        for ($attempt = 0; $attempt < 64; $attempt++) {
            try {
                $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . ($table === 'supplier' ? 'id' : 'supplier_id') . ' = ?')->execute([$supplierId]);
                return;
            } catch (\PDOException $e) {
                if ($depth > 16 || (int) ($e->errorInfo[1] ?? 0) !== 1451
                    || preg_match('/`[^`]+`\.`([^`]+)`, CONSTRAINT/', (string) $e->getMessage(), $m) !== 1) {
                    throw $e;
                }
                self::deleteRows($pdo, $m[1], $supplierId, $depth + 1);
            }
        }
    }
}
