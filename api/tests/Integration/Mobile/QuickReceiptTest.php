<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Mobile;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response as HttpResponse;
use DI\Container;
use MyInvoice\Action\Eet\EetCapabilitiesAction;
use MyInvoice\Action\Eet\EetPaymentHistoryAction;
use MyInvoice\Action\Eet\EetRecordAction;
use MyInvoice\Action\Invoice\PublicReceiptAction;
use MyInvoice\Action\Invoice\ReceiptLinkAction;
use MyInvoice\Action\Mobile\CancelQuickReceiptAction;
use MyInvoice\Action\Mobile\PosSalesReportAction;
use MyInvoice\Action\Mobile\QuickReceiptAction;
use MyInvoice\Action\Mobile\PosReceiptReturnAction;
use MyInvoice\Action\Mobile\PosShiftAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Repository\WarehouseRepository;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\Accounting\Cash\CashRegisterService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Eet\EetCorrectionService;
use MyInvoice\Service\Eet\EetCredentialProvider;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\Eet\Transport\EetTransportInterface;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Mobile\PosShiftService;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Mobile\QuickReceiptService;
use MyInvoice\Service\Pdf\CashDocumentPdfRenderer;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Pdf\ReportPdfRendererBase;
use MyInvoice\Service\Stock\StockDocumentService;
use MyInvoice\Service\Pos\ComgateTerminalClient;
use MyInvoice\Service\Pos\PosTerminalService;
use MyInvoice\Service\Stock\StockLevelService;
use MyInvoice\Tests\Support\ScriptedEetTransport;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testKitchenDeviceRejectsNewSalesAndRecoversEarlierCashOnce(): void
    {
        $body = ['device_id' => $this->deviceId] + $this->cashBody();
        $original = $this->post($body, 'sale-before-kitchen');
        self::assertSame(201, $original->getStatusCode());

        $offline = $this->container->get(\MyInvoice\Service\Mobile\PosOfflineAuthorization::class);
        $this->clock->modify('-10 minutes');
        $lease = $offline->issue($this->supplierId, $this->userId, $this->deviceId, $this->registerId);
        $otherDrawer = $offline->issue($this->supplierId, $this->userId, $this->deviceId, $this->registerId + 1);
        $this->clock->modify('+10 minutes');

        $this->db->pdo()->prepare("UPDATE eet_devices SET pos_profile = 'kitchen', pos_profile_changed_at = '2026-11-02 08:55:00.000000' WHERE id = ?")
            ->execute([$this->deviceId]);
        $blocked = $this->post($body, 'new-kitchen-sale');
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('pos_kitchen_only', $this->json($blocked)['error']['code']);
        self::assertSame(200, $this->post($body, 'sale-before-kitchen')->getStatusCode());

        $past = ['deferred_cash' => true, 'payment_received' => true, 'confirmed_amount' => '298.00',
            'cash_register_id' => $this->registerId, 'received_at' => '2026-11-02T09:52:00+01:00'] + $body;
        self::assertSame(409, $this->post($past, 'unsigned-kitchen-cash')->getStatusCode());
        self::assertSame(409, $this->post($past + $otherDrawer, 'wrong-drawer-lease')->getStatusCode());
        $expired = ['received_at' => '2026-11-01T09:52:00+01:00'] + $past + $lease;
        self::assertSame(409, $this->post($expired, 'before-signed-lease')->getStatusCode());
        $past += $lease;
        $valid = $this->post($past, 'old-kitchen-cash');
        self::assertSame(201, $valid->getStatusCode(), (string) $valid->getBody());
        self::assertSame(200, $this->post($past, 'old-kitchen-cash')->getStatusCode());
        $after = ['received_at' => '2026-11-02T09:57:00+01:00'] + $past;
        self::assertSame(409, $this->post($after, 'late-kitchen-cash')->getStatusCode());
        self::assertSame(2, $this->rows('payment_events'));

        $shift = $this->container->get(PosShiftAction::class);
        $opening = $shift->open($this->request('POST', [
            'device_id' => $this->deviceId, 'cash_register_id' => $this->registerId, 'opening_amount' => '100.00',
        ], ['Idempotency-Key' => 'open-kitchen-shift']), new Psr7Response());
        self::assertSame(409, $opening->getStatusCode(), (string) $opening->getBody());
        self::assertSame('pos_kitchen_only', $this->json($opening)['error']['code']);

        $mock = new MockHandler([]);
        $terminal = $this->terminalFixture($mock);
        self::assertFalse($terminal->available($this->supplierId, $this->deviceId));
        try {
            $terminal->start($this->supplierId, $this->userId, 'a2345678-9876-4321-8712-a23456789123',
                ['channel' => 'card_terminal'] + $body, true);
            self::fail('Kuchyňské zařízení nesmí odeslat požadavek na terminál.');
        } catch (\MyInvoice\Service\Mobile\QuickReceiptException $error) {
            self::assertSame('pos_kitchen_only', $error->errorCode);
        }
        self::assertSame(0, $this->rows('pos_terminal_attempts'));
    }

    public function testCashAndCardSplitOneInvoiceAndKeepDrawerAndEetAmountsSeparate(): void
    {
        $body = [
            'device_id' => $this->deviceId,
            'cash_register_id' => $this->registerId,
            'payment_received' => true,
            'received_at' => '2026-11-02T09:52:00+01:00',
            'confirmed_amount' => '298.00',
            'received_amount' => '100.00',
            'payment_parts' => ['cash' => '48.00', 'card_terminal' => '250.00'],
        ] + $this->cashBody();
        $posted = $this->post($body, 'split-cash-card-01');
        self::assertSame(201, $posted->getStatusCode(), (string) $posted->getBody());
        $receipt = $this->json($posted);
        self::assertSame('paid', $receipt['states']['document']);
        self::assertSame('52.00', $receipt['payment']['change_amount']);
        self::assertSame('48.00', $this->scalar('SELECT total_amount FROM cash_documents WHERE id = ?', [$receipt['cash_document']['id']]));
        self::assertSame(['cash' => '48.00', 'card_terminal' => '250.00'], array_column($receipt['payment']['parts'], 'amount', 'channel'));
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(2, $this->rows('payment_events'));
        self::assertSame(2, $this->rows('eet_records'));
        self::assertSame(200, $this->post($body, 'split-cash-card-01')->getStatusCode());
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(2, $this->rows('payment_events'));
    }

    public function testSplitRejectsDifferenceBeforeRecordingAnyPayment(): void
    {
        $posted = $this->post([
            'device_id' => $this->deviceId,
            'cash_register_id' => $this->registerId,
            'payment_received' => true,
            'received_at' => '2026-11-02T09:52:00+01:00',
            'confirmed_amount' => '298.00',
            'payment_parts' => ['cash' => '48.00', 'card_terminal' => '251.00'],
        ] + $this->cashBody(), 'split-cash-card-invalid');
        self::assertSame(422, $posted->getStatusCode());
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('payment_events'));
    }

    public function testDeferredCashUsesSupplyDateAndReplaysOriginalSale(): void
    {
        $body = [
            'deferred_cash' => true,
            'device_id' => $this->deviceId,
            'cash_register_id' => $this->registerId,
            'payment_received' => true,
            'received_at' => '2026-11-01T22:17:00+01:00',
            'confirmed_amount' => '298.00',
        ] + $this->cashBody();
        $response = $this->post($body, 'deferred-cash-01');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $receipt = $this->json($response);
        $invoice = $this->row('SELECT issue_date, tax_date FROM invoices WHERE id = ?', [$receipt['invoice']['id']]);
        self::assertSame('2026-11-02', $invoice['issue_date']);
        self::assertSame('2026-11-01', $invoice['tax_date']);
        self::assertSame(200, $this->post($body, 'deferred-cash-01')->getStatusCode());
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
    }

    public function testDeferredCashCannotRecordAnotherPaymentChannel(): void
    {
        $response = $this->post([
            'deferred_cash' => true,
            'channel' => 'card_terminal',
            'device_id' => $this->deviceId,
            'cash_register_id' => $this->registerId,
            'payment_received' => true,
            'received_at' => '2026-11-01T22:17:00+01:00',
            'confirmed_amount' => '298.00',
        ] + $this->cashBody(withReceived: false), 'deferred-cash-card');
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->rows('payment_events'));
    }

    public function testTerminalChargesOnlyOnceAndIssuesAfterAuthenticatedMatchingProviderProof(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b71';
        $id = 'MOCK-CARD-452';
        $record = ['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
            'curr' => 'CZK', 'tip' => 0, 'reversed' => false];
        $mock = new MockHandler([
            self::terminalJson(['code' => 0, 'transId' => $id]),
            self::terminalJson(['status' => 'PAID', 'price' => 1] + $record),
            self::terminalJson(['status' => 'PENDING'] + $record),
            self::terminalJson(['status' => 'PAID'] + $record),
        ]);
        $terminal = $this->terminalFixture($mock);
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId] + $this->cashBody(withReceived: false);
        $started = $terminal->start($this->supplierId, $this->userId, $key, $sale, true);
        self::assertSame('pending', $started['status']);
        self::assertSame(29800, $started['amount_cents']);
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame($started, $terminal->start($this->supplierId, $this->userId, $key, $sale, true));
        self::assertSame(3, $mock->count());
        try {
            $terminal->sync($this->supplierId, $this->userId, $key, true);
            self::fail('Cizí částka z terminálu nesmí vystavit doklad.');
        } catch (QuickReceiptException $e) {
            self::assertSame('pos_terminal_unverified', $e->errorCode);
        }
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame('pending', $terminal->sync($this->supplierId, $this->userId, $key, true)['status']);
        $paid = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame('completed', $paid['status']);
        self::assertSame('paid', $paid['receipt']['states']['document']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(0, $this->rows('cash_documents'));
        $replay = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame($paid['receipt']['receipt_id'], $replay['receipt']['receipt_id']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(0, $mock->count());
    }

    public function testPosTerminalReversalOnlySendsDeleteOnceAndCompletesAfterMatchingReversal(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b70';
        $id = 'MOCK-CARD-452';
        $paid = ['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
            'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID', 'amountRefunded' => '0'];
        $history = [];
        [$sale, $action] = $this->terminalReversalFixture($key, $id, $history, [
            self::terminalJson($paid),
            new ConnectException('Synthetic lost response', new HttpRequest('DELETE', 'https://terminal.invalid')),
            self::terminalJson(['refId' => 'different-sale', 'reversed' => true] + $paid),
            self::terminalJson(['status' => 'CANCELLED'] + $paid),
            self::terminalJson(['reversed' => true] + $paid),
        ]);
        [$args, $creditId] = $this->prepareTerminalReturn($action, $sale);
        self::assertSame('available', $this->terminalReturnState($action, $args));
        $finishArgs = $args + ['credit' => $creditId];
        $start = $this->request('POST', ['terminal_action' => 'start']);
        $verify = $this->request('POST', ['terminal_action' => 'verify']);
        $pending = $action->complete($start, new Psr7Response(), $finishArgs);
        self::assertSame(200, $pending->getStatusCode(), (string) $pending->getBody());
        self::assertSame('pending', $this->json($pending)['terminal_reversal']);
        self::assertSame('pending', $this->terminalReturnState($action, $args));
        $default = $this->db->pdo()->prepare('UPDATE eet_settings SET default_device_id = ? WHERE supplier_id = ?');
        $default->execute([null, $this->supplierId]);
        $devices = $this->container->get(\MyInvoice\Service\Eet\EetDeviceRepository::class);
        try {
            $devices->update($this->supplierId, $this->deviceId, ['pos_profile' => 'kitchen']);
            self::fail('Zařízení během rozpracovaného storna nelze přepnout do kuchyně.');
        } catch (\MyInvoice\Service\Eet\EetException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertStringContainsString('nedokončené storno', $e->getMessage());
        }
        $default->execute([$this->deviceId, $this->supplierId]);
        self::assertSame('draft', $this->scalar('SELECT status FROM invoices WHERE supplier_id = ? AND id = ?', [$this->supplierId, $creditId]));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));

        $manual = $action->complete($this->request('POST', ['device_id' => $this->deviceId]), new Psr7Response(), $finishArgs);
        self::assertSame(409, $manual->getStatusCode());
        self::assertSame('pos_reversal_manual_blocked', $this->json($manual)['error']['code']);
        $stillPending = $action->complete($start, new Psr7Response(), $finishArgs);
        self::assertSame('pending', $this->json($stillPending)['terminal_reversal']);
        self::assertSame(1, $this->rows('eet_records'));
        $foreign = $verify->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame(404, $action->complete($foreign, new Psr7Response(), $finishArgs)->getStatusCode());
        $complete = $action->complete($verify, new Psr7Response(), $finishArgs);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        self::assertSame('paid', $this->json($complete)['status']);
        self::assertSame('-298.00', $this->json($complete)['eet_amount'] ?? null);
        self::assertSame('-298.00', $this->scalar("SELECT total_amount FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame('paid', $this->json($action->complete($verify, new Psr7Response(), $finishArgs))['status']);
        self::assertSame(2, $this->rows('eet_records'));
        self::assertSame(2, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('pos_terminal_reversals'));
        self::assertSame(['POST','GET','GET','DELETE','GET','GET','GET'], array_map(static fn (array $i): string => $i['request']->getMethod(), $history));
        self::assertSame('/v2.0/terminalPayment/transId/' . $id . '.json', $history[3]['request']->getUri()->getPath());
    }

    public function testPosTerminalReversalRefusalKeepsManualOnlyAfterMatchedUnreversedStatus(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b72';
        $id = 'MOCK-CARD-453';
        $paid = ['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
            'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID'];
        $history = [];
        [$sale, $action] = $this->terminalReversalFixture($key, $id, $history, [
            self::terminalJson(['transId' => 'OTHER-CARD-453'] + $paid),
            self::terminalJson($paid),
            self::terminalJson(['code' => 1400]),
            self::terminalJson(['code' => 1400]),
            self::terminalJson($paid),
        ]);
        [$args, $creditId] = $this->prepareTerminalReturn($action, $sale);
        $finishArgs = $args + ['credit' => $creditId];
        $start = $this->request('POST', ['terminal_action' => 'start']);
        $bad = $action->complete($start, new Psr7Response(), $finishArgs);
        self::assertSame(409, $bad->getStatusCode());
        self::assertSame('pos_reversal_not_started', $this->json($bad)['error']['code']);
        self::assertSame(0, $this->rows('pos_terminal_reversals'));

        $rejectedWithoutStatus = $action->complete($start, new Psr7Response(), $finishArgs);
        self::assertSame(200, $rejectedWithoutStatus->getStatusCode(), (string) $rejectedWithoutStatus->getBody());
        self::assertSame('pending', $this->json($rejectedWithoutStatus)['terminal_reversal']);
        $manual = $this->request('POST', ['device_id' => $this->deviceId]);
        self::assertSame(409, $action->complete($manual, new Psr7Response(), $finishArgs)->getStatusCode());
        $verify = $this->request('POST', ['terminal_action' => 'verify']);
        self::assertSame('rejected', $this->json($action->complete($verify, new Psr7Response(), $finishArgs))['terminal_reversal']);
        self::assertSame(1, $this->rows('eet_records'));

        self::assertSame('paid', $this->json($action->complete($manual, new Psr7Response(), $finishArgs))['status']);
        self::assertSame(2, $this->rows('eet_records'));
        self::assertSame(['POST','GET','GET','GET','DELETE','GET','GET'], array_map(static fn (array $i): string => $i['request']->getMethod(), $history));
    }

    public function testPosTerminalReversalLeavesPartialReturnsManual(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b73';
        $id = 'MOCK-CARD-454';
        $history = [];
        [$sale, $action] = $this->terminalReversalFixture($key, $id, $history, []);
        [$args, $creditId] = $this->prepareTerminalReturn($action, $sale, partial: true);
        self::assertNull($this->terminalReturnState($action, $args));
        $finishArgs = $args + ['credit' => $creditId];
        $start = $this->request('POST', ['terminal_action' => 'start']);
        $rejected = $action->complete($start, new Psr7Response(), $finishArgs);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertSame('pos_reversal_unavailable', $this->json($rejected)['error']['code']);
        self::assertSame(0, $this->rows('pos_terminal_reversals'));
        self::assertSame(1, $this->rows('eet_records'));
        $complete = $action->complete($this->request('POST', ['device_id' => $this->deviceId]), new Psr7Response(), $finishArgs);
        self::assertSame('paid', $this->json($complete)['status']);
        self::assertSame('-121.00', $this->json($complete)['eet_amount'] ?? null);
        $query = $this->request('GET', query: ['return_view' => 'paid']);
        $paid = $this->json($action->list($query, new Psr7Response()))['items'];
        self::assertSame([(int) $creditId], array_column($paid, 'invoice_id'));
        self::assertSame('-121.00', $paid[0]['eet_amount']);
        self::assertSame($this->scalar("SELECT status FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]), $this->json($complete)['eet_status']);
        self::assertSame('-121.00', $this->scalar("SELECT total_amount FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame(['POST','GET'], array_map(static fn (array $i): string => $i['request']->getMethod(), $history));
    }

    public function testPosTerminalReversalDoesNotInferRefundDateAcrossMidnight(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b74';
        $id = 'MOCK-CARD-455';
        $paid = ['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
            'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID'];
        $history = [];
        [$sale, $action] = $this->terminalReversalFixture($key, $id, $history, [
            self::terminalJson($paid),
            self::terminalJson(['code' => 1500]),
            self::terminalJson($paid),
            self::terminalJson(['reversed' => true] + $paid),
        ]);
        [$args, $creditId] = $this->prepareTerminalReturn($action, $sale);
        $finishArgs = $args + ['credit' => $creditId];
        $start = $this->request('POST', ['terminal_action' => 'start']);
        self::assertSame('pending', $this->json($action->complete($start, new Psr7Response(), $finishArgs))['terminal_reversal']);
        $this->clock->modify('+1 day');
        $verify = $this->request('POST', ['terminal_action' => 'verify']);
        $review = $action->complete($verify, new Psr7Response(), $finishArgs);
        self::assertSame(200, $review->getStatusCode(), (string) $review->getBody());
        self::assertSame('review', $this->json($review)['terminal_reversal']);
        self::assertSame('review', $this->terminalReturnState($action, $args));
        self::assertSame('confirmed', $this->scalar('SELECT status FROM pos_terminal_reversals WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame('draft', $this->scalar('SELECT status FROM invoices WHERE supplier_id = ? AND id = ?', [$this->supplierId, $creditId]));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(['POST','GET','GET','DELETE','GET','GET'], array_map(static fn (array $i): string => $i['request']->getMethod(), $history));
    }

    private function terminalReversalFixture(string $key, string $id, array &$history, array $responses): array
    {
        $mock = new MockHandler([
            self::terminalJson(['code' => 0, 'transId' => $id]),
            self::terminalJson(['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
                'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID']),
            ...$responses,
        ]);
        $handler = HandlerStack::create($mock);
        $handler->push(\GuzzleHttp\Middleware::history($history));
        $client = new ComgateTerminalClient(new Client(['handler' => $handler]));
        $config = new Config(['pos' => ['terminals' => [
            $this->supplierId => [$this->deviceId => ['login' => 'synthetic', 'secret' => 'test-only']],
        ]]]);
        $terminal = new PosTerminalService($this->db, $config, $this->container->get(QuickReceiptService::class),
            $client, $this->clock, $this->container->get(DocumentLockService::class));
        $this->container->set(PosTerminalService::class, $terminal);
        $this->container->set(ComgateTerminalClient::class, $client);
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId] + $this->cashBody(withReceived: false);
        $terminal->start($this->supplierId, $this->userId, $key, $sale, true);
        $paid = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame('paid', $paid['receipt']['states']['document']);
        return [$paid['receipt'], $this->container->get(PosReceiptReturnAction::class)];
    }

    private function prepareTerminalReturn(PosReceiptReturnAction $action, array $sale, bool $partial = false): array
    {
        $args = ['id' => (string) $sale['receipt_id']];
        $original = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        $items = $partial
            ? [['id' => $original['items'][0]['id'], 'quantity' => '1']]
            : array_map(static fn (array $row): array => ['id' => $row['id'], 'quantity' => $row['quantity']], $original['items']);
        $prepared = $action->prepare($this->request('POST', ['channel' => 'card_terminal', 'items' => $items],
            ['Idempotency-Key' => 'synthetic-terminal-refund']), new Psr7Response(), $args);
        self::assertSame(200, $prepared->getStatusCode(), (string) $prepared->getBody());
        return [$args, (string) $this->json($prepared)['invoice_id']];
    }

    private function terminalReturnState(PosReceiptReturnAction $action, array $args): ?string
    {
        $data = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        return $data['returns'][0]['terminal_reversal'] ?? null;
    }

    public function testTerminalFinishesAgainstTheSameWarehouseAfterDeviceIsReassigned(): void
    {
        [$base, $branch, $item] = $this->posWarehouseFixture();
        $key = 'a4d5ba50-8851-4920-9e90-d5fd2809aa2a';
        $id = 'MOCK-CARD-BRANCH';
        $mock = new MockHandler([
            self::terminalJson(['code' => 0, 'transId' => $id]),
            self::terminalJson(['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 24200,
                'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID']),
        ]);
        $terminal = $this->terminalFixture($mock);
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId,
            'items' => [['stock_item_id' => $item, 'quantity' => '2', 'unit_price' => '121', 'vat_rate' => 21]]];
        self::assertSame('pending', $terminal->start($this->supplierId, $this->userId, $key, $sale, true)['status']);
        $this->assignPosWarehouse($base);
        $paid = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame('completed', $paid['status']);
        self::assertSame('paid', $paid['receipt']['states']['document']);
        self::assertSame($branch, (int) $this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?',
            [$paid['receipt']['invoice']['id']]));
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(10000, $levels->current($this->supplierId, $base, $item)['qtyT']);
        self::assertSame(2000, $levels->current($this->supplierId, $branch, $item)['qtyT']);
        $replay = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame($paid['receipt']['receipt_id'], $replay['receipt']['receipt_id']);
        self::assertTrue($replay['receipt']['idempotent_replay']);
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(0, $mock->count());
    }

    public function testTerminalTimeoutRequiresOriginalProviderReferenceWithoutStartingAgain(): void
    {
        $key = '1c9316ba-8853-46d4-b631-9c2a565a0432';
        $id = 'MOCK-CARD-461';
        $mock = new MockHandler([
            new ConnectException('synthetic timeout', new HttpRequest('POST', 'https://test.invalid')),
            self::terminalJson(['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
                'curr' => 'CZK', 'reversed' => false, 'status' => 'PAID']),
        ]);
        $terminal = $this->terminalFixture($mock);
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId] + $this->cashBody(withReceived: false);
        self::assertSame('unknown', $terminal->start($this->supplierId, $this->userId, $key, $sale, true)['status']);
        self::assertSame('unknown', $terminal->start($this->supplierId, $this->userId, $key, $sale, true)['status']);
        self::assertSame('unknown', $terminal->sync($this->supplierId, $this->userId, $key, true)['status']);
        self::assertSame(1, $mock->count());
        self::assertSame('completed', $terminal->sync($this->supplierId, $this->userId, $key, true, $id)['status']);
        self::assertSame(1, $this->rows('payment_events'));
    }

    public function testTerminalPaidAfterRecoveryAcrossMidnightUsesOriginalDateOnlyOnce(): void
    {
        $key = '67660595-85a3-4f90-b2d0-41f31109db9b';
        $id = 'MOCK-CARD-559';
        $mock = new MockHandler([
            self::terminalJson(['code' => 0, 'transId' => $id]),
            self::terminalJson(['code' => 0, 'transId' => $id, 'refId' => $key, 'price' => 29800,
                'curr' => 'CZK', 'reversed' => false, 'status' => 'PAID']),
        ]);
        $terminal = $this->terminalFixture($mock);
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId] + $this->cashBody(withReceived: false);
        $this->clock->modify('+13 hours +50 minutes');
        self::assertSame('pending', $terminal->start($this->supplierId, $this->userId, $key, $sale, true)['status']);
        $this->clock->modify('+20 minutes');

        $awaiting = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertSame('paid', $awaiting['status']);
        self::assertTrue($awaiting['requires_payment_time']);
        self::assertSame(0, $this->rows('invoices'));
        try {
            $terminal->sync($this->supplierId, $this->userId, $key, true, receivedAt: '2026-11-02T22:00:00+01:00');
            self::fail('Čas platby před zahájením musí být odmítnut.');
        } catch (QuickReceiptException $e) {
            self::assertSame('validation_failed', $e->errorCode);
        }
        self::assertSame(0, $this->rows('invoices'));

        $paid = $terminal->sync($this->supplierId, $this->userId, $key, true, receivedAt: '2026-11-02T23:56:18+01:00');
        self::assertSame('completed', $paid['status']);
        $invoice = $this->row('SELECT issue_date, tax_date FROM invoices WHERE id = ?', [$paid['receipt']['invoice']['id']]);
        self::assertSame(['issue_date' => '2026-11-03', 'tax_date' => '2026-11-02'], $invoice);
        self::assertSame('2026-11-02', $this->scalar('SELECT paid_on FROM invoice_payments WHERE invoice_id = ?', [$paid['receipt']['invoice']['id']]));
        self::assertSame('2026-11-02 23:56:18', $this->scalar('SELECT sale_at FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame($paid['receipt']['receipt_id'], $terminal->sync($this->supplierId, $this->userId, $key, true)['receipt']['receipt_id']);
        self::assertSame(1, $this->rows('invoices'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(0, $mock->count());
    }

    private static function terminalJson(array $payload): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function terminalFixture(MockHandler $responses): PosTerminalService
    {
        $config = new Config(['pos' => ['terminals' => [
            $this->supplierId => [$this->deviceId => ['login' => 'synthetic', 'secret' => 'test-only']],
        ]]]);
        return new PosTerminalService(
            $this->db,
            $config,
            $this->container->get(QuickReceiptService::class),
            new ComgateTerminalClient(new Client(['handler' => HandlerStack::create($responses)])),
            $this->clock,
            $this->container->get(DocumentLockService::class),
        );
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
    private function consumerSale(): array
    {
        return ['channel' => 'cash', 'consumer_sale' => true, 'items' => [
            ['description' => 'Dubový stůl', 'quantity' => 1, 'unit_price' => '30000', 'vat_rate' => 21],
        ]];
    }

    public function testConsumerSalePostsVatOnceAndRecordsOnePaymentAndSale(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', auto_post_invoices = 1 WHERE id = ?")->execute([$this->supplierId]);
        $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $sale = $this->consumerSale();
        $response = $this->container->get(QuickReceiptAction::class)(
            $this->request('POST', $sale, ['Idempotency-Key' => 'consumer-cash-001'])->withAttribute('api.versioned', true),
            new Psr7Response(),
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $result = $this->json($response);
        $invoice = $result['invoice'];
        self::assertTrue($invoice['is_consumer_sale']);
        self::assertSame('/api/v1/invoices/' . $invoice['id'] . '/pdf', $invoice['pdf_url']);
        self::assertFalse($invoice['is_simplified']);
        self::assertSame('paid', $invoice['status']);
        self::assertSame('24793.39', $invoice['total_without_vat']);
        self::assertSame('5206.61', $invoice['total_vat']);
        self::assertSame('30000.00', $invoice['total_with_vat']);
        self::assertSame('confirmed', $result['states']['eet']);
        self::assertSame('30000.00', $this->scalar('SELECT total_amount FROM eet_records WHERE supplier_id = ?', [$this->supplierId]));
        $stmt = $pdo->prepare("SELECT LEFT(a.account_code, 3), SUM(IF(l.side = 'debit', l.amount, -l.amount))
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.source_type = 'invoice' AND e.source_id = ? AND e.posted_at IS NOT NULL
            GROUP BY LEFT(a.account_code, 3) ORDER BY 1");
        $stmt->execute([$this->supplierId, $invoice['id']]);
        self::assertSame([311 => '30000.00', 343 => '-5206.61', 602 => '-24793.39'], $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        $report = $this->container->get(\MyInvoice\Service\Report\KontrolniHlaseniBuilder::class)->build($this->supplierId, 2026, 11);
        $kh = (new \SimpleXMLElement($report['xml']))->DPHKH1;
        self::assertCount(0, $kh->VetaA4);
        self::assertSame('24793.39', (string) $kh->VetaA5['zakl_dane1']);
        self::assertSame('5206.61', (string) $kh->VetaA5['dan1']);
        self::assertSame($invoice['id'], $this->json($this->post($sale, 'consumer-cash-001'))['invoice']['id']);
        self::assertSame(409, $this->post(['consumer_sale' => false] + $sale, 'consumer-cash-001')->getStatusCode());
        foreach (['invoices', 'cash_documents', 'invoice_payments', 'payment_events', 'eet_records'] as $table) {
            self::assertSame(1, $this->rows($table), $table);
        }
    }

    public function testConsumerSaleSurvivesTerminalPreflightAndCapture(): void
    {
        $key = '2794eb27-aa06-4544-8895-7e8298e67b72';
        $terminal = $this->terminalFixture(new MockHandler([
            self::terminalJson(['code' => 0, 'transId' => 'MOCK-CARD-658']),
            self::terminalJson(['code' => 0, 'transId' => 'MOCK-CARD-658', 'refId' => $key, 'price' => 3000000,
                'curr' => 'CZK', 'tip' => 0, 'reversed' => false, 'status' => 'PAID']),
        ]));
        $sale = ['channel' => 'card_terminal', 'device_id' => $this->deviceId] + $this->consumerSale();
        $started = $terminal->start($this->supplierId, $this->userId, $key, $sale, true);
        self::assertSame(3000000, $started['amount_cents']);
        self::assertSame(0, $this->rows('invoices'));
        $paid = $terminal->sync($this->supplierId, $this->userId, $key, true);
        self::assertTrue($paid['receipt']['invoice']['is_consumer_sale']);
        self::assertSame('card_terminal', $paid['receipt']['payment']['channel']);
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame(0, $this->rows('cash_documents'));
    }

    public function testConsumerSaleCardReturnKeepsDocumentKindAndReversesSale(): void
    {
        $sale = $this->json($this->post(['channel' => 'card_terminal'] + $this->consumerSale(), 'consumer-return-001'));
        $action = $this->container->get(PosReceiptReturnAction::class);
        [$args, $credit] = $this->prepareTerminalReturn($action, $sale);
        $completed = $action->complete($this->request('POST', ['device_id' => $this->deviceId]), new Psr7Response(), $args + ['credit' => $credit]);
        self::assertSame(200, $completed->getStatusCode(), (string) $completed->getBody());
        self::assertSame('-30000.00', $this->json($completed)['eet_amount']);
        $refund = $this->row('SELECT * FROM invoices WHERE id = ?', [$credit]);
        self::assertSame(1, (int) $refund['is_consumer_sale']);
        self::assertSame(0, (int) $refund['is_simplified']);
        self::assertSame('-5206.61', $refund['total_vat']);
    }

    public function testConsumerSaleStockPriceApprovalKeepsDocumentKind(): void
    {
        [$item, $level, $warehouse] = $this->posPricingFixture();
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', auto_post_invoices = 1 WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare("UPDATE stock_items SET revenue_account_code = '604' WHERE supplier_id = ? AND id = ?")->execute([$this->supplierId, $item]);
        $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        $this->assignPosWarehouse($warehouse);
        $this->container->get(StockItemRepository::class)->setSalePrice($this->supplierId, $item, '20000');
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $quote = $action->quote($this->request('POST', [
            'price_level_id' => $level,
            'items' => [['stock_item_id' => $item, 'quantity' => '1', 'key' => 'table']],
        ]), new Psr7Response());
        $args = ['quote' => $this->json($quote)['token']];
        $request = ['channel' => 'card_terminal', 'device_id' => $this->deviceId];
        $approved = $action->authorize($this->request('POST', $request + ['consumer_sale' => true]), new Psr7Response(), $args);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());
        self::assertTrue($this->json($approved)['consumer_sale']);
        self::assertSame(409, $action->authorize($this->request('POST', $request), new Psr7Response(), $args)->getStatusCode());
        $paid = $action->complete($this->request('POST', ['received_at' => '2026-11-02T10:00:00+01:00']), new Psr7Response(), $args);
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        self::assertTrue($this->json($paid)['invoice']['is_consumer_sale']);
        self::assertSame('19360.00', $this->json($paid)['payment']['amount']);
        self::assertSame(9000, $this->container->get(StockLevelService::class)->current($this->supplierId, $warehouse, $item)['qtyT']);
        self::assertSame('16000.00', $this->scalar("SELECT SUM(l.amount)
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.source_type = 'invoice' AND e.source_id = ? AND e.posted_at IS NOT NULL
            AND a.account_code = '604' AND l.side = 'credit'", [$this->supplierId, $this->json($paid)['invoice']['id']]));
    }

    public function testConsumerSaleRecoveryAcrossMonthBoundaryKeepsVatPeriod(): void
    {
        $this->clock->modify('+28 days');
        $body = ['channel' => 'card_terminal'] + $this->consumerSale();
        $body['items'][] = ['description' => 'Potraviny', 'quantity' => 1, 'unit_price' => '1120', 'vat_rate' => 12];
        $received = ['payment_received' => true, 'confirmed_amount' => '31120.00', 'received_at' => '2026-11-30T09:55:00+01:00'];
        $blocked = $this->container->get(QuickReceiptService::class)->create($this->supplierId, $this->userId,
            'consumer-month-end', $received + $body, true, documentBlock: new QuickReceiptException('period_closed', 'Uzavřeno', 409));
        self::assertNull($blocked['invoice']);
        $this->clock->modify('+1 day');
        $done = $this->post(['resume_receipt_id' => $blocked['receipt_id']] + $body, 'consumer-month-resume');
        self::assertSame(201, $done->getStatusCode(), (string) $done->getBody());
        $id = $this->json($done)['invoice']['id'];
        self::assertSame('2026-11-30', $this->scalar('SELECT tax_date FROM invoices WHERE id = ?', [$id]));
        self::assertSame(1, $this->rows('payment_events'));
        self::assertSame(1, $this->rows('eet_records'));
        $report = $this->container->get(\MyInvoice\Service\Report\KontrolniHlaseniBuilder::class)->build($this->supplierId, 2026, 11);
        $kh = (new \SimpleXMLElement($report['xml']))->DPHKH1;
        self::assertSame('5206.61', (string) $kh->VetaA5['dan1']);
        self::assertSame('120.00', (string) $kh->VetaA5['dan2']);
    }

    public function testConsumerSaleOneCentOverLimitCanRoundDownToLimitInCash(): void
    {
        $this->db->pdo()->prepare("UPDATE supplier SET default_rounding_mode = 'auto' WHERE id = ?")->execute([$this->supplierId]);
        $sale = $this->consumerSale();
        $sale['items'][0]['unit_price'] = '10000.01';
        $response = $this->post($sale, 'consumer-sale-rounded');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertTrue($this->json($response)['invoice']['is_consumer_sale']);
        self::assertSame('10000.00', $this->json($response)['payment']['amount']);
        $sale['items'][0]['unit_price'] = '10000.00';
        unset($sale['consumer_sale']);
        $regular = $this->json($this->post($sale, 'consumer-sale-limit'));
        self::assertTrue($regular['invoice']['is_simplified']);
        self::assertFalse($regular['invoice']['is_consumer_sale']);
    }

    public function testConsumerSaleCannotBeUsedForOtherTransactions(): void
    {
        $sale = $this->consumerSale();
        foreach ([
            ['consumer_sale' => 'false'], ['client_id' => $this->client()], ['channel' => 'stored_value'],
            ['channel' => 'qr_in_person'], ['contact_context' => 'remote'],
            ['items' => [['description' => 'Volná položka'] + $sale['items'][0]]],
            ['items' => [['vat_rate' => 0] + $sale['items'][0]]],
            ['items' => [['unit_price' => '10000'] + $sale['items'][0]]],
        ] as $i => $change) {
            $response = $this->post($change + $sale, 'consumer-invalid-' . $i);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        }
        self::assertSame(0, $this->rows('invoices'));
        self::assertSame(0, $this->rows('payment_events'));
    }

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
        $changeProfile = $this->db->pdo()->prepare('UPDATE eet_devices SET pos_profile = ? WHERE id = ?');
        $changeProfile->execute(['kitchen', $this->deviceId]);
        $blocked = $this->post($cash, 'rcpt-qr-switch');
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('pos_kitchen_only', $this->json($blocked)['error']['code']);
        self::assertSame(0, $this->rows('invoice_payments'));
        $changeProfile->execute(['standard', $this->deviceId]);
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
        $changeProfile = $this->db->pdo()->prepare('UPDATE eet_devices SET pos_profile = ? WHERE id = ?');
        $changeProfile->execute(['kitchen', $this->deviceId]);
        try {
            $command->confirmIntent($this->supplierId, $this->userId, $publicId, 'rcpt-qr-confirm', []);
            self::fail('Kuchyň nesmí potvrdit nový QR příkaz bez bankovní úhrady.');
        } catch (\MyInvoice\Service\Eet\EetCommandException $e) {
            self::assertSame(422, $e->httpStatus);
        }
        self::assertSame(0, $this->rows('eet_records'));
        $changeProfile->execute(['standard', $this->deviceId]);
        $confirmed = $command->confirmIntent($this->supplierId, $this->userId, $publicId, 'rcpt-qr-confirm', []);
        self::assertSame('operator_confirmed', $confirmed['payment_order_status']);
        self::assertSame('pending', $confirmed['bank_verification_status']);
        self::assertSame(0, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('eet_records'));
        $paid = $this->post(['resume_receipt_id' => $created['receipt_id']] + $this->cashBody(), 'rcpt-qr-can-not-switch');
        self::assertSame(409, $paid->getStatusCode(), (string) $paid->getBody());
        self::assertSame(1, $this->rows('eet_records'));
    }

    public function testQrBankCreditAlreadyPairedCanBeConfirmedWithoutAnotherInvoicePayment(): void
    {
        $created = $this->prepareQrReceipt('pos-qr-bank-paired');
        $intent = $created['payment']['intent'];
        self::assertFalse($intent['bank_credit_found']);
        $invoiceId = (int) $created['invoice']['id'];
        $symbol = $intent['qr']['variable_symbol'];
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO bank_statements
            (supplier_id, file_name, file_hash, account_number, bank_code, currency, statement_date)
            VALUES (?, 'Synthetic QR', ?, '1000000005', '0100', 'CZK', '2026-11-02')")
            ->execute([$this->supplierId, hash('sha256', random_bytes(20))]);
        $statementId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO bank_transactions
            (statement_id, posted_at, amount, currency, variable_symbol, matched_invoice_id, match_status)
            VALUES (?, '2026-11-02', 298, 'CZK', '112233', ?, 'manual')")
            ->execute([$statementId, $invoiceId]);
        $movementId = (int) $pdo->lastInsertId();
        $payment = $this->container->get(InvoicePaymentService::class)
            ->recordPayment($invoiceId, 298, '2026-11-02', [
                'source' => 'bank', 'bank_transaction_id' => $movementId, 'variable_symbol' => $symbol,
            ]);
        $request = ['channel' => 'qr_in_person'] + $this->cashBody(withReceived: false);
        $detail = fn (): array => $this->json($this->post($request, 'pos-qr-bank-paired'));
        self::assertFalse($detail()['payment']['intent']['bank_credit_found']);
        $pdo->prepare('UPDATE bank_transactions SET variable_symbol = ? WHERE id = ?')->execute([$symbol, $movementId]);
        $pdo->prepare("UPDATE bank_statements SET account_number = '123' WHERE id = ?")->execute([$statementId]);
        self::assertFalse($detail()['payment']['intent']['bank_credit_found']);
        $pdo->prepare("UPDATE bank_statements SET account_number = '1000000005' WHERE id = ?")->execute([$statementId]);
        self::assertTrue($detail()['payment']['intent']['bank_credit_found']);
        self::assertSame(0, $this->rows('eet_records'));

        $command = $this->container->get(\MyInvoice\Service\Eet\EetPaymentCommand::class);
        $confirm = fn (): array => $command->confirmIntent(
            $this->supplierId, $this->userId, $intent['public_id'], 'pos-qr-bank-confirm', [],
        );
        $confirmed = $confirm();
        self::assertSame('settled', $confirmed['payment_order_status']);
        self::assertSame('verified', $confirmed['bank_verification_status']);
        self::assertSame('settled', $confirmed['accounting_settlement_status']);
        self::assertSame($payment['payment_id'], (int) $confirmed['allocations'][0]['invoice_payment_id']);
        self::assertSame($movementId, (int) $confirmed['allocations'][0]['bank_transaction_id']);
        self::assertTrue($confirm()['idempotent_replay']);
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('eet_records'));
        self::assertSame('settled', $detail()['states']['money']);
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
        $shifts = $this->container->get(PosShiftService::class);
        $this->clock->modify('-15 minutes');
        $original = $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'shift-with-pending-cash', '10.00');
        $this->clock->modify('+15 minutes');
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
        $shifts->close($this->supplierId, $original['id'], $this->userId, '308.00', 'Doklad čeká na doúčtování.', '10.00');
        $this->clock->modify('+1 minute');
        $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'shift-after-pending-cash', '50.00');

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class)->reset();
        $done = $this->post(['resume_receipt_id' => $pending['receipt_id']] + $body, 'rcpt-actual-closed-doc');
        self::assertSame(201, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame('paid', $this->json($done)['states']['document']);
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('invoice_payments'));
        self::assertSame(1, $this->rows('payment_events'));
        $shift = $shifts->status($this->supplierId, $this->registerId);
        self::assertSame('50.00', $shift['active']['expected_amount']);
        self::assertSame('298.00', $shift['latest_closed']['late_net_amount']);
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

    public function testPosThermalReceiptPrintUsesExactWidthAndDoesNotMutateSale(): void
    {
        $response = $this->post($this->cashBody(), 'pos-thermal-paper-amounts');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $original = $this->json($response);
        $args = ['id' => (string) $original['invoice']['id']];
        $action = $this->container->get(\MyInvoice\Action\Invoice\PdfAction::class);
        $counts = fn (): array => array_map($this->rows(...), [
            'quick_receipts', 'payment_events', 'eet_records', 'cash_documents', 'receipt_links',
        ]);
        $source = $counts();
        $pdfs = [];
        foreach (['58', '80', '58'] as $width) {
            $printed = $action($this->request('GET', query: ['paper' => $width]), new Psr7Response(), $args);
            self::assertSame(200, $printed->getStatusCode(), (string) $printed->getBody());
            self::assertSame('application/pdf', $printed->getHeaderLine('Content-Type'));
            self::assertSame('no-store', $printed->getHeaderLine('Cache-Control'));
            self::assertStringContainsString('-' . $width . 'mm.pdf', $printed->getHeaderLine('Content-Disposition'));
            $bytes = (string) $printed->getBody();
            self::assertSame((string) strlen($bytes), $printed->getHeaderLine('Content-Length'));
            [$pdf, $fullText] = $this->thermalPdfText($bytes, (int) $width);
            self::assertCount(1, $pdf->getPages());
            foreach (['Synthetic Účtenky s.r.o.', 'Zjednodušený daňový doklad', 'Káva', 'Koláč', '21 %', '12 %',
                'Uhrazeno', '298,00 CZK', 'Evidence tržby (EET)', 'Testovací evidence (Playground)', 'CZ00000019',
                '2. 11. 2026 10:00:00', 'TEST-POK-0001-ff'] as $text) {
                self::assertStringContainsString($text, $fullText);
            }
            self::assertStringNotContainsString('https://', $fullText);
            $pdfs[] = $fullText;
        }
        self::assertSame($pdfs[0], $pdfs[2]);
        self::assertSame($source, $counts());
        self::assertNull($this->scalar('SELECT pdf_path FROM invoices WHERE id = ?', [(int) $args['id']]));
        self::assertSame(422, $action($this->request('GET', query: ['paper' => '60']), new Psr7Response(), $args)->getStatusCode());

        $render = $this->request('GET', query: ['paper' => '80']);
        self::assertSame(403, $action($render->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'), new Psr7Response(), $args)->getStatusCode());
        $foreign = $render->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame(404, $action($foreign, new Psr7Response(), $args)->getStatusCode());

        $a4 = $action($this->request('GET'), new Psr7Response(), $args);
        self::assertSame(200, $a4->getStatusCode(), (string) $a4->getBody());
        [, $a4Text] = $this->thermalPdfText((string) $a4->getBody(), 210);
        self::assertStringNotContainsString('TEST-POK-0001-ff', $a4Text);
    }

    public function testConsumerPurchasePrintsFromPosAndPublicReceiptLink(): void
    {
        $response = $this->post($this->consumerSale(), 'pos-pdf-proof-of-purchase');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $sale = $this->json($response);
        $invoiceId = (int) $sale['invoice']['id'];
        $token = $this->tokenFrom((string) $sale['public_receipt_url']);

        $public = $this->container->get(PublicReceiptAction::class);
        $action = $this->container->get(\MyInvoice\Action\Invoice\PdfAction::class);
        $args = ['id' => (string) $invoiceId];
        $responses = [
            [$action($this->request('GET'), new Psr7Response(), $args), 210],
            [$action($this->request('GET', query: ['paper' => '58']), new Psr7Response(), $args), 58],
            [$action($this->request('GET', query: ['paper' => '80']), new Psr7Response(), $args), 80],
            [$public->pdf($this->publicRequest(), new Psr7Response(), ['token' => $token]), 210],
        ];
        foreach ($responses as [$printed, $width]) {
            self::assertSame(200, $printed->getStatusCode(), (string) $printed->getBody());
            $bytes = (string) $printed->getBody();
            [, $text] = $this->thermalPdfText($bytes, $width);
            foreach (['Doklad o zakoupení', 'Synthetic Účtenky s.r.o.', '2. 11. 2026', 'Dubový stůl', '30 000,00 CZK'] as $required) {
                self::assertStringContainsString($required, $text);
            }
            self::assertStringNotContainsString('daňový doklad', $text);
            self::assertStringNotContainsString('Odběratel', $text);
            self::assertStringNotContainsString('/EmbeddedFiles', $bytes);
        }
    }

    public function testPosThermalReceiptBreaksLongDocumentsAndReloadsConfirmation(): void
    {
        $items = [];
        $description = 'Čerstvá žemle s pečenou dýní a medvědím česnekem ze zahrady s domácím sezónním sýrem';
        for ($i = 1; $i <= 42; $i++) {
            $items[] = ['description' => sprintf('Položka %02d. %s', $i, $description), 'quantity' => 1,
                'unit_price' => '10', 'vat_rate' => 12, 'prices_include_vat' => true];
        }
        $items[0]['description'] .= ' ' . str_repeat('ŽluťoučkýKůň', 12);
        $response = $this->post(['items' => $items, 'received_amount' => '500'] + $this->cashBody(), 'pos-thermal-extra-lines');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $args = ['id' => (string) $this->json($response)['invoice']['id']];
        $action = $this->container->get(\MyInvoice\Action\Invoice\PdfAction::class);
        $request = $this->request('GET', query: ['paper' => '58']);

        $this->db->pdo()->prepare("UPDATE eet_records SET status = 'pending', pok = NULL WHERE supplier_id = ?")->execute([$this->supplierId]);
        $result = $action($request, new Psr7Response(), $args);
        self::assertSame(200, $result->getStatusCode(), (string) $result->getBody());
        [$pdf, $text] = $this->thermalPdfText((string) $result->getBody(), 58);
        self::assertGreaterThan(1, count($pdf->getPages()));
        self::assertStringContainsString('Položka 01.', $text);
        self::assertStringContainsString('Položka 42.', $text);
        self::assertStringContainsString(str_repeat('ŽluťoučkýKůň', 12), preg_replace('/\s+/u', '', $text));
        self::assertStringContainsString('420,00 CZK', $text);
        self::assertStringContainsString('Potvrzení finanční správou zatím není k dispozici.', $text);
        self::assertStringNotContainsString('TEST-POK', $text);

        $pok = 'TEST-POK-' . str_repeat('0123456789', 3);
        $this->db->pdo()->prepare("UPDATE eet_records SET status = 'confirmed', pok = ? WHERE supplier_id = ?")->execute([$pok, $this->supplierId]);
        $result = $action($request, new Psr7Response(), $args);
        self::assertSame(200, $result->getStatusCode(), (string) $result->getBody());
        [, $confirmed] = $this->thermalPdfText((string) $result->getBody(), 58);
        self::assertStringContainsString($pok, preg_replace('/\s+/u', '', $confirmed));
        self::assertStringNotContainsString('zatím není k dispozici', $confirmed);
    }

    public function testPosThermalPrintingAllowsOnlyCompletedPosDocuments(): void
    {
        $action = $this->container->get(\MyInvoice\Action\Invoice\PdfAction::class);
        $request = $this->request('GET', query: ['paper' => '80']);
        $pending = $this->prepareQrReceipt('pos-thermal-unpaid-qr');
        self::assertSame(404, $action($request, new Psr7Response(), ['id' => (string) $pending['invoice']['id']])->getStatusCode());

        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);
        $sale = $this->json($this->post($this->cashBody(), 'pos-thermal-return-original'));
        $returns = $this->container->get(PosReceiptReturnAction::class);
        $saleArgs = ['id' => (string) $sale['receipt_id']];
        $original = $this->json($returns->detail($this->request('GET'), new Psr7Response(), $saleArgs));
        self::assertTrue($original['thermal_printable']);
        $body = ['items' => [['id' => $original['items'][0]['id'], 'quantity' => '1']], 'channel' => 'cash', 'cash_register_id' => $this->registerId];
        $prepared = $returns->prepare($this->request('POST', $body, ['Idempotency-Key' => 'pos-thermal-return-credit']),
            new Psr7Response(), $saleArgs);
        self::assertSame(200, $prepared->getStatusCode(), (string) $prepared->getBody());
        $creditId = (string) $this->json($prepared)['invoice_id'];
        self::assertSame(404, $action($request, new Psr7Response(), ['id' => $creditId])->getStatusCode());
        $completed = $returns->complete($this->request('POST', ['device_id' => $this->deviceId]), new Psr7Response(), $saleArgs + ['credit' => $creditId]);
        self::assertSame(200, $completed->getStatusCode(), (string) $completed->getBody());
        $returned = $action($request, new Psr7Response(), ['id' => $creditId]);
        self::assertSame(200, $returned->getStatusCode(), (string) $returned->getBody());
        [, $text] = $this->thermalPdfText((string) $returned->getBody(), 80);
        foreach (['Vratka', 'Oprava tržby (EET)', '-121,00 CZK', (string) $sale['invoice']['number']] as $value) {
            self::assertStringContainsString($value, $text);
        }
    }

    private function thermalPdfText(string $bytes, int $width): array
    {
        self::assertStringStartsWith('%PDF-', $bytes);
        self::assertGreaterThan(0, preg_match_all('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([\d.]+)/', $bytes, $boxes));
        foreach ($boxes[1] as $box) {
            self::assertEqualsWithDelta($width * 72 / 25.4, (float) $box, 0.1);
        }
        $pdf = (new \Smalot\PdfParser\Parser())->parseContent($bytes);
        return [$pdf, preg_replace('/\s+/u', ' ', $pdf->getText())];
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

    public function testPosShiftPostsBankTransfersAndFreezesCountedCashWithReplayProtection(): void
    {
        $action = $this->container->get(PosShiftAction::class);
        $scope = ['cash_register_id' => $this->registerId, 'device_id' => $this->deviceId];
        $open = $this->request('POST', $scope + ['opening_amount' => '100.00'], ['Idempotency-Key' => 'shift-open-1']);
        $result = $action->open($open, new Psr7Response());
        self::assertSame(201, $result->getStatusCode(), (string) $result->getBody());
        $created = $this->json($result);
        $args = ['id' => (string) $created['id']];
        self::assertSame('2026-11-02T09:00:00.000000Z', $created['opened_at']);
        self::assertSame('100.00', $created['expected_amount']);
        self::assertSame($created, $this->json($action->open($open, new Psr7Response())));
        self::assertSame(409, $action->open($open->withHeader('Idempotency-Key', 'shift-open-2'), new Psr7Response())->getStatusCode());

        $this->clock->modify('+10 minutes');
        $deposit = ['direction' => 'in', 'amount' => '50.00', 'note' => 'Převod z banky 47'];
        $request = $this->request('POST', $deposit, ['Idempotency-Key' => 'shift-transfer-1']);
        $result = $action->transfer($request, new Psr7Response(), $args);
        self::assertSame(201, $result->getStatusCode(), (string) $result->getBody());
        $posted = $this->json($result);
        self::assertSame('150.00', $posted['shift']['expected_amount']);
        self::assertSame($posted, $this->json($action->transfer($request, new Psr7Response(), $args)));
        self::assertSame(409, $action->transfer($request->withParsedBody(['amount' => '55.00'] + $deposit), new Psr7Response(), $args)->getStatusCode());
        $this->clock->modify('+1 minute');

        $withdrawal = $this->json($action->transfer($this->request('POST',
            ['direction' => 'out', 'amount' => '10.05', 'note' => 'Odvod do banky'],
            ['Idempotency-Key' => 'shift-transfer-2']), new Psr7Response(), $args));
        self::assertSame('139.95', $withdrawal['shift']['expected_amount']);
        self::assertSame(2, $this->rows('cash_documents'));
        self::assertSame(0, $this->rows('eet_records'));
        self::assertSame('transfer', $this->scalar('SELECT purpose FROM cash_documents WHERE id = ?', [$posted['cash_document_id']]));
        $cash = $this->container->get(CashDocumentService::class);
        $this->clock->modify('+1 minute');
        $cash->reverse($this->supplierId, $withdrawal['cash_document_id'], ['reason' => 'Odvod se neprovedl'], $this->userId);
        $this->clock->modify('+1 minute');
        $sale = $this->post($this->cashBody(), 'pos-shift-cash-sale');
        self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
        $card = $this->post(['channel' => 'card_terminal'] + $this->cashBody(withReceived: false), 'pos-shift-card-sale');
        self::assertSame(201, $card->getStatusCode(), (string) $card->getBody());
        $view = $this->json($action->status($this->request('GET', query: array_map('strval', $scope)), new Psr7Response()));
        self::assertSame('448.00', $view['active']['expected_amount']);
        self::assertTrue($view['can_move']);

        $close = $this->request('POST', ['expected_amount' => '139.95', 'counted_amount' => '448.00']);
        $stale = $action->close($close, new Psr7Response(), $args);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('pos_shift_cash_changed', $this->json($stale)['error']['code']);

        $close = $close->withParsedBody(['expected_amount' => '448.00', 'counted_amount' => '447.50']);
        self::assertSame(422, $action->close($close, new Psr7Response(), $args)->getStatusCode());
        $close = $close->withParsedBody($close->getParsedBody() + ['note' => 'Kontrolní rozdíl']);
        $closed = $this->json($action->close($close, new Psr7Response(), $args));
        self::assertSame('closed', $closed['status']);
        self::assertSame('448.00', $closed['expected_amount']);
        self::assertSame('447.50', $closed['counted_amount']);
        self::assertSame('-0.50', $closed['difference_amount']);
        self::assertSame($closed, $this->json($action->close($close, new Psr7Response(), $args)));
        self::assertSame($closed, $this->json($action->open($open, new Psr7Response())));

        $history = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        self::assertCount(4, $history['movements']);
        self::assertSame(['post', 'reverse', 'post', 'post'], array_column($history['movements'], 'operation'));
        self::assertSame(['in', 'in', 'out', 'in'], array_column($history['movements'], 'direction'));
        self::assertSame(4, (int) $this->scalar("SELECT COUNT(*) FROM activity_log WHERE supplier_id = ? AND action IN ('pos.shift_opened', 'pos.shift_closed', 'pos.shift_cash_transfer')",
            [$this->supplierId]));
        try {
            $cash->deleteDocument($this->supplierId, $withdrawal['cash_document_id']);
            self::fail('Auditovaný pokladní doklad se nesmí natvrdo smazat.');
        } catch (\MyInvoice\Service\Accounting\Cash\CashException $e) {
            self::assertSame('pos_shift_cash_document', $e->errorCode);
        }
    }

    public function testPosShiftKeepsLatePaidCashInOriginalClosedShiftAndIsolatesTenant(): void
    {
        $shifts = $this->container->get(PosShiftService::class);
        $first = $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'original-shift', '100.00');
        $this->clock->modify('+15 minutes');
        $shifts->close($this->supplierId, $first['id'], $this->userId, '100.00', null, '100.00');
        $this->clock->modify('+1 minute');
        $second = $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'later-shift', '75.00');

        $result = $this->post([
            'payment_received' => true, 'confirmed_amount' => '298.00', 'received_at' => '2026-11-02T10:05:00+01:00',
        ] + $this->cashBody(), 'receipt-recovered-after-shift-close');
        self::assertSame(201, $result->getStatusCode(), (string) $result->getBody());
        $status = $shifts->status($this->supplierId, $this->registerId);
        self::assertSame($second['id'], $status['active']['id']);
        self::assertSame('75.00', $status['active']['expected_amount']);
        self::assertSame('100.00', $status['latest_closed']['expected_amount']);
        self::assertSame('100.00', $status['latest_closed']['counted_amount']);
        self::assertSame('298.00', $status['latest_closed']['late_net_amount']);
        self::assertSame(1, $status['latest_closed']['late_movement_count']);
        $history = $shifts->detail($this->supplierId, $first['id'], null);
        self::assertTrue($history['movements'][0]['is_late']);
        self::assertSame('2026-11-02T09:05:00.000000Z', $history['movements'][0]['occurred_at']);

        $action = $this->container->get(PosShiftAction::class);
        $foreign = $this->request('GET')->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame(404, $action->detail($foreign, new Psr7Response(), ['id' => (string) $first['id']])->getStatusCode());
        $token = $this->request('GET')->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $action->detail($token, new Psr7Response(), ['id' => (string) $first['id']])->getStatusCode());
    }

    public function testPosReturnIsRefusedBeforePayoutWhenDeviceOrPeriodBlocksCompletion(): void
    {
        $shifts = $this->container->get(PosShiftService::class);
        $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'preflight-shift', '25.00');
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);
        $sale = $this->json($this->post($this->cashBody(), 'pos-return-preflight-sale'));
        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $sale['receipt_id']];
        $summary = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        $body = ['items' => [['id' => $summary['items'][0]['id'], 'quantity' => '1']], 'channel' => 'cash',
            'cash_register_id' => $this->registerId, 'device_id' => $this->deviceId];

        $this->db->pdo()->prepare('UPDATE eet_devices SET active = 0 WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->deviceId]);
        $refused = $action->prepare($this->request('POST', $body, ['Idempotency-Key' => 'pos-return-preflight']), new Psr7Response(), $args);
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));

    }

    public function testPosReturnIsRefusedBeforePayoutInLockedPeriod(): void
    {
        $shifts = $this->container->get(PosShiftService::class);
        $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'preflight-lock-shift', '25.00');
        $this->db->pdo()->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);
        $sale = $this->json($this->post($this->cashBody(), 'pos-return-preflight-lock-sale'));
        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $sale['receipt_id']];
        $summary = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        $body = ['items' => [['id' => $summary['items'][0]['id'], 'quantity' => '1']], 'channel' => 'cash',
            'cash_register_id' => $this->registerId, 'device_id' => $this->deviceId];
        $this->db->pdo()->prepare('INSERT INTO accounting_supplier_settings (supplier_id, locked_until) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE locked_until = VALUES(locked_until)')->execute([$this->supplierId, '2099-12-31']);
        // Prodej výše si stav dne uložil do mezipaměti služby. V provozu má každý požadavek vlastní instanci.
        $locks = $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class);
        foreach (['cache', 'lockedUntilCache'] as $property) {
            (new \ReflectionProperty($locks, $property))->setValue($locks, []);
        }
        $locked = $action->prepare($this->request('POST', $body, ['Idempotency-Key' => 'pos-return-preflight-lock']), new Psr7Response(), $args);
        self::assertSame(409, $locked->getStatusCode(), (string) $locked->getBody());
        self::assertSame('period_closed', $this->json($locked)['error']['code']);
        self::assertSame(1, $this->rows('cash_documents'));
    }

    public function testPosPartialCashReturnCreatesOneCreditNoteCashExpenseAndNegativeSale(): void
    {
        $shifts = $this->container->get(PosShiftService::class);
        $shift = $shifts->open($this->supplierId, $this->registerId, $this->deviceId, $this->userId, 'return-shift', '25.00');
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
        $view = function (string $mode, array $params = []) use ($action): array {
            $result = $action->list($this->request('GET', query: ['return_view' => $mode] + $params), new Psr7Response());
            self::assertSame(200, $result->getStatusCode());
            return $this->json($result)['items'];
        };
        $open = $view('open');
        self::assertSame([$return['invoice_id']], array_column($open, 'invoice_id'));
        self::assertSame('draft', $open[0]['status']);
        self::assertSame([], $view('paid'));
        self::assertSame([], $view('open', ['device_id' => 99999999]));
        self::assertSame([], $view('open', ['before_receipt' => $sale['receipt_id'], 'before_credit' => $return['invoice_id']]));
        self::assertSame(422, $action->list($this->request('GET', query: ['return_view' => 'open', 'before_credit' => -5]), new Psr7Response())->getStatusCode());
        self::assertSame($return, $this->json($action->prepare($request, new Psr7Response(), $args)));
        self::assertSame(1, $this->rows('cash_documents'));
        self::assertSame(1, $this->rows('eet_records'));

        $changed = $request->withParsedBody(['items' => [['id' => $summary['items'][0]['id'], 'quantity' => '2']]] + $body);
        self::assertSame(409, $action->prepare($changed, new Psr7Response(), $args)->getStatusCode());
        $request = $this->request('POST', ['device_id' => $this->deviceId]);
        $complete = $action->complete($request, new Psr7Response(), $args + ['credit' => (string) $return['invoice_id']]);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        self::assertSame('paid', $this->json($complete)['status']);
        self::assertSame('-121.00', $this->json($complete)['eet_amount'] ?? null);
        self::assertSame([], $view('open'));
        $paid = $view('paid', ['q' => $sale['invoice']['number']]);
        self::assertSame([$return['invoice_id']], array_column($paid, 'invoice_id'));
        self::assertSame('-121.00', $paid[0]['eet_amount']);
        self::assertSame('121.00', $paid[0]['amount']);
        self::assertSame($sale['receipt_id'], $paid[0]['receipt_id']);
        $foreign = $this->request('GET', query: ['return_view' => 'paid'])->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        self::assertSame([], $this->json($action->list($foreign, new Psr7Response()))['items']);
        foreach ([['invoices' => 1], ['eet' => 1], [], ['invoices' => 1, 'eet' => 1]] as $perm) {
            $req = $this->request('GET')->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(99, 'Tester', 'staff', true, $perm));
            $rr = $this->json($action->detail($req, new Psr7Response(), $args))['returns'][0];
            self::assertSame(count($perm) === 2, isset($rr['eet_status']));
            self::assertSame(count($perm) === 2, isset($rr['eet_amount']));
            self::assertArrayNotHasKey('eet_missing', $rr);
            self::assertSame(403, $action->list($req->withQueryParams(['return_view' => 'open']), new Psr7Response())->getStatusCode());
        }
        self::assertSame($this->scalar("SELECT status FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]), $this->json($complete)['eet_status']);
        self::assertSame('-121.00', $this->scalar("SELECT total_amount FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame($this->deviceId, (int) $this->scalar("SELECT device_id FROM eet_records WHERE supplier_id = ? AND kind = 'correction'", [$this->supplierId]));
        self::assertSame('121.00', $this->scalar("SELECT total_amount FROM cash_documents WHERE supplier_id = ? AND doc_type = 'out'", [$this->supplierId]));
        self::assertSame(200, $action->complete($request, new Psr7Response(), $args + ['credit' => (string) $return['invoice_id']])->getStatusCode());
        self::assertSame(2, $this->rows('cash_documents'));
        self::assertSame(2, $this->rows('eet_records'));

        $balance = $shifts->detail($this->supplierId, $shift['id'], null)['shift'];
        self::assertSame('298.00', $balance['incoming_amount']);
        self::assertSame('121.00', $balance['outgoing_amount']);
        self::assertSame('202.00', $balance['expected_amount']);
        $fresh = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        self::assertSame('1.000', $fresh['items'][0]['available_quantity']);
        self::assertSame('-121.00', $fresh['returns'][0]['eet_amount']);
        self::assertSame($this->json($complete)['eet_status'], $fresh['returns'][0]['eet_status']);
        $bad = $action->prepare($changed->withHeader('Idempotency-Key', 'pos-return-over-quantity'), new Psr7Response(), $args);
        self::assertSame(409, $bad->getStatusCode(), (string) $bad->getBody());
        self::assertSame('pos_return_quantity', $this->json($bad)['error']['code']);
        $list = $this->json($action->list($this->request('GET', query: ['device_id' => (string) $this->deviceId,
            'q' => (string) $sale['invoice']['number']]), new Psr7Response()));
        self::assertSame('121.00', $list['items'][0]['returned_amount']);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM payment_event_allocations WHERE supplier_id=? AND invoice_id=?')
                ->execute([$this->supplierId, $return['invoice_id']]);
            self::assertTrue($view('paid')[0]['eet_missing']);
            $restricted = $this->request('GET')->withAttribute('auth.effective_role',
                new \MyInvoice\Security\EffectiveRole(99, 'Tester', 'staff', true, ['invoices' => 1]));
            $hidden = $this->json($action->detail($restricted, new Psr7Response(), $args))['returns'][0];
            self::assertArrayNotHasKey('eet_missing', $hidden);
            self::assertSame(2, $this->rows('cash_documents'));
        } finally {
            $pdo->rollBack();
        }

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
        self::assertSame('-298.00', $this->json($completed)['eet_amount'] ?? null);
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

    public static function posStockAccountingModes(): iterable
    {
        yield 'daňová evidence' => [false];
        yield 'způsob A' => [true];
    }

    #[DataProvider('posStockAccountingModes')]
    public function testPosPartialReturnRestoresOriginalStockAtOriginalCost(bool $methodA): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1,
            stock_fifo_from = '2026-11-01', stock_fifo_opening_basis = 'book' WHERE id = ?")
            ->execute([$this->supplierId]);
        if ($methodA) {
            $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry', accounting_enabled = 1, stock_method = 'A' WHERE id = ?")
                ->execute([$this->supplierId]);
            $pdo->prepare("INSERT INTO stock_accounting_methods (supplier_id, starts_on, method) VALUES (?, '2026-01-01', 'A')")
                ->execute([$this->supplierId]);
            $this->container->get(AccountingPeriodRepository::class)->create($this->supplierId, 2026, '2026-01-01', '2026-12-31');
        }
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
        $report = $this->json(($this->container->get(PosSalesReportAction::class))(
            $this->request('GET', query: ['from' => '2026-11-02', 'to' => '2026-11-02', 'include_margin' => '1']),
            new Psr7Response()));
        self::assertSame('302.50', $report['totals']['net_total']);
        self::assertSame('bank_transfer', $report['channels'][0]['channel']);
        self::assertSame('complete', $report['margin']['state']);
        self::assertSame(2, $report['margin']['summary']['complete_lines']);
        self::assertSame('250.00', $report['margin']['summary']['revenue_czk']);
        self::assertSame('50.00', $report['margin']['summary']['cost_czk']);
        self::assertSame('200.00', $report['margin']['summary']['gross_profit_czk']);
        $stmt = $pdo->prepare("SELECT a.account_code, SUM(IF(l.side = 'debit', l.amount, -l.amount))
            FROM journal_entries e JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id
            WHERE e.supplier_id = ? AND e.source_type = 'stock'
            GROUP BY a.account_code ORDER BY a.account_code");
        $stmt->execute([$this->supplierId]);
        self::assertSame($methodA ? [131 => '-200.00', 132 => '150.00', 504 => '50.00'] : [], $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function testPosCampaignUsesBothPragueDayBoundariesAndCompletesEarlierPayment(): void
    {
        [$item, $level] = $this->posPricingFixture();
        $repo = $this->container->get(\MyInvoice\Repository\StockPriceLevelRepository::class);
        $normal = $repo->insert($this->supplierId, [
            'code' => 'STANDARD', 'name' => 'Průběžná hladina', 'default_discount_pct' => '0', 'is_active' => true, 'display_order' => 0,
        ]);
        $edit = $this->container->get(\MyInvoice\Action\Eshop\PriceLevelAction::class);
        $changed = $edit->update($this->request('PUT', [
            'pos_campaign_name' => 'Syntetická prodejní akce', 'pos_campaign_from' => '2026-11-03', 'pos_campaign_to' => '2026-11-03',
        ]), new Psr7Response(), ['id' => $level]);
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $list = fn (): array => $this->json($action->levels($this->request('GET'), new Psr7Response()));
        $quote = fn (): ResponseInterface => $action->quote($this->request('POST', [
            'price_level_id' => $level,
            'items' => [['stock_item_id' => $item, 'quantity' => '1.000', 'key' => 'stock']],
        ]), new Psr7Response());
        $authorize = $this->request('POST', ['channel' => 'card_terminal', 'device_id' => $this->deviceId]);

        $this->clock->modify('2026-11-02 23:59:59');
        self::assertSame([$normal], array_column($list(), 'id'));
        self::assertSame(422, $quote()->getStatusCode());
        self::assertNotNull($repo->activeLevel($this->supplierId, $level));

        $this->clock->modify('+1 second');
        $available = array_column($list(), null, 'id');
        self::assertSame('Syntetická prodejní akce', $available[$level]['campaign_name']);
        self::assertSame('2026-11-03', $available[$level]['campaign_from']);
        self::assertSame('2026-11-03', $available[$level]['campaign_to']);
        self::assertSame(201, $quote()->getStatusCode());
        self::assertArrayHasKey($normal, $available);

        $this->clock->modify('2026-11-03 23:59:55');
        $liveQuote = $this->json($quote());
        $staleQuote = $this->json($quote());
        self::assertSame('Syntetická prodejní akce', $liveQuote['campaign_name']);
        self::assertSame('2026-11-03T23:00:00.000Z', $liveQuote['expires_at']);
        $args = ['quote' => $liveQuote['token']];
        $approved = $action->authorize($authorize, new Psr7Response(), $args);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());
        self::assertSame($liveQuote['expires_at'], $this->json($approved)['expires_at']);
        self::assertSame('96.80', $this->json($approved)['amount']);

        $this->clock->modify('2026-11-04 00:00:00');
        self::assertSame([$normal], array_column($list(), 'id'));
        self::assertSame(422, $quote()->getStatusCode());
        self::assertSame(409, $action->authorize($authorize, new Psr7Response(), ['quote' => $staleQuote['token']])->getStatusCode());
        self::assertSame(409, $action->authorize($authorize, new Psr7Response(), $args)->getStatusCode());
        self::assertNotNull($repo->activeLevel($this->supplierId, $level));

        $after = $this->request('POST', ['received_at' => '2026-11-04T00:00:00+01:00']);
        self::assertSame(409, $action->complete($after, new Psr7Response(), $args)->getStatusCode());
        self::assertSame(0, $this->rows('payment_events'));
        $before = $this->request('POST', ['received_at' => '2026-11-03T23:59:59+01:00']);
        $paid = $action->complete($before, new Psr7Response(), $args);
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $receipt = $this->json($paid);
        self::assertSame('96.80', $receipt['payment']['amount']);
        self::assertSame('2026-11-03', $this->scalar('SELECT paid_on FROM payment_events WHERE supplier_id = ?', [$this->supplierId]));
        self::assertSame($receipt['receipt_id'], $this->json($action->complete($before, new Psr7Response(), $args))['receipt_id']);
        self::assertSame(1, $this->rows('payment_events'));
    }

    public function testPosPriceLevelKeepsCardGrossPriceExact(): void
    {
        [$item, $level, $warehouse] = $this->posPricingFixture();
        $this->assignPosWarehouse($warehouse);
        // Karta se zadanou cenou s DPH 149,90 (bez DPH dopočet 123,884298, zpět by vyšlo 149,900001).
        $this->db->pdo()->prepare('UPDATE stock_items SET sale_price_without_vat = ?, sale_price_with_vat = ? WHERE supplier_id = ? AND id = ?')
            ->execute(['123.884298', '149.90', $this->supplierId, $item]);
        $this->db->pdo()->prepare('UPDATE stock_price_levels SET default_discount_pct = 0 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $level]);
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $quoteResponse = $action->quote($this->request('POST', [
            'price_level_id' => $level,
            'items' => [['stock_item_id' => $item, 'quantity' => '1.000', 'key' => 'exact']],
        ]), new Psr7Response());
        self::assertSame(201, $quoteResponse->getStatusCode(), (string) $quoteResponse->getBody());
        $quote = $this->json($quoteResponse);
        self::assertSame('149.90', $quote['items'][0]['unit_price']);
        self::assertSame('149.90', $quote['items'][0]['list_unit_price']);

        $authorized = $action->authorize($this->request('POST', ['channel' => 'card_terminal', 'device_id' => $this->deviceId]),
            new Psr7Response(), ['quote' => $quote['token']]);
        self::assertSame(200, $authorized->getStatusCode(), (string) $authorized->getBody());
        self::assertSame('149.90', $this->json($authorized)['amount']);
    }

    public function testPosPriceLevelFreezesQuantityPriceAndOriginalVatForPartialReturn(): void
    {
        [$item, $level, $warehouse] = $this->posPricingFixture();
        $this->assignPosWarehouse($warehouse);
        $replacement = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'JINY', 'name' => 'Jiný prodejní sklad',
        ]);
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $quoteResponse = $action->quote($this->request('POST', [
            'price_level_id' => $level,
            'items' => [['stock_item_id' => $item, 'quantity' => '2.500', 'key' => 'cart-line', 'unit_price' => '0.01']],
        ]), new Psr7Response());
        self::assertSame(201, $quoteResponse->getStatusCode(), (string) $quoteResponse->getBody());
        $quote = $this->json($quoteResponse);
        self::assertSame('96.80', $quote['items'][0]['unit_price']);
        self::assertSame('121.00', $quote['items'][0]['list_unit_price']);
        self::assertSame('price_level_discount', $quote['items'][0]['price_source']);
        $args = ['quote' => $quote['token']];
        $request = ['channel' => 'card_terminal', 'device_id' => $this->deviceId];
        $paidAt = ['received_at' => '2026-11-02T10:00:00+01:00'];
        self::assertSame(409, $action->complete($this->request('POST', $paidAt), new Psr7Response(), $args)->getStatusCode());

        $authorized = $action->authorize($this->request('POST', $request), new Psr7Response(), $args);
        self::assertSame(200, $authorized->getStatusCode(), (string) $authorized->getBody());
        self::assertSame('242.00', $this->json($authorized)['amount']);
        self::assertSame($this->json($authorized),
            $this->json($action->authorize($this->request('POST', $request), new Psr7Response(), $args)));
        self::assertSame(409, $action->authorize($this->request('POST', [
            'channel' => 'cash', 'cash_register_id' => $this->registerId, 'device_id' => $this->deviceId,
        ]), new Psr7Response(), $args)->getStatusCode());
        self::assertSame(422, $action->complete($this->request('POST', $paidAt + [
            'items' => [['quantity' => '9', 'unit_price' => '1']],
        ]), new Psr7Response(), $args)->getStatusCode());
        self::assertSame(422, $action->complete($this->request('POST', $paidAt + [
            'deferred_cash' => true,
        ]), new Psr7Response(), $args)->getStatusCode());
        self::assertSame(0, $this->rows('payment_events'));

        $this->db->pdo()->prepare('UPDATE stock_price_levels SET default_discount_pct = 33 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $level]);
        $this->container->get(StockItemRepository::class)->setSalePrice($this->supplierId, $item, '200');
        $this->assignPosWarehouse($replacement);
        $done = $action->complete($this->request('POST', $paidAt), new Psr7Response(), $args);
        self::assertSame(201, $done->getStatusCode(), (string) $done->getBody());
        $result = $this->json($done);
        self::assertNull($result['document_issue'] ?? null, (string) $done->getBody());
        self::assertSame('242.00', $result['payment']['amount']);
        self::assertSame('confirmed', $result['states']['eet']);
        self::assertSame($level, (int) $this->scalar('SELECT price_level_id FROM invoices WHERE id = ?', [$result['invoice']['id']]));
        self::assertSame($warehouse, (int) $this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?',
            [$result['invoice']['id']]));
        $fields = $this->db->pdo()->prepare('SELECT unit_price_without_vat, list_unit_price, line_discount_pct,
            total_without_vat, total_vat FROM invoice_items WHERE invoice_id = ?');
        $fields->execute([$result['invoice']['id']]);
        self::assertSame(['96.800000','121.000000','20.000','200.00','42.00'], $fields->fetch(\PDO::FETCH_NUM));

        $this->clock->modify('+12 minutes');
        $again = $action->complete($this->request('POST', $paidAt), new Psr7Response(), $args);
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame($result['receipt_id'], $this->json($again)['receipt_id']);
        self::assertSame(1, $this->rows('quick_receipts'));
        self::assertSame(1, $this->rows('payment_events'));

        $returns = $this->container->get(PosReceiptReturnAction::class);
        $returnArgs = ['id' => (string) $result['receipt_id']];
        $detail = $this->json($returns->detail($this->request('GET'), new Psr7Response(), $returnArgs));
        $creditRequest = $this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1.000']], 'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-priced-partial-return']);
        $this->assertPosRefundPaid($returns, $returnArgs, $creditRequest, '96.80');
        $credit = $this->json($returns->prepare($creditRequest, new Psr7Response(), $returnArgs));
        $fields->execute([$credit['invoice_id']]);
        self::assertSame(['96.800000','121.000000','20.000','-80.00','-16.80'], $fields->fetch(\PDO::FETCH_NUM));
    }

    public function testPosPriceLevelApprovalIsCompanyCashierAndPermissionBoundAndExpiresBeforePayment(): void
    {
        [$item, $level] = $this->posPricingFixture();
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $body = ['price_level_id' => $level, 'items' => [['stock_item_id' => $item, 'key' => 'one', 'quantity' => '1']]];
        $request = $this->request('POST', $body);
        $cashier = new \MyInvoice\Security\EffectiveRole(1, 'Pokladní', 'staff', true, [
            'stock' => 1, 'invoices.create' => 2, 'invoices.issue' => 2, 'invoices.mark_paid' => 2,
        ]);
        $limited = $request->withAttribute('auth.effective_role', $cashier);
        self::assertSame(403, $action->quote($limited, new Psr7Response())->getStatusCode());
        $bearer = $request->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $action->quote($bearer, new Psr7Response())->getStatusCode());

        $quote = $this->json($action->quote($request, new Psr7Response()));
        $args = ['quote' => $quote['token']];
        $method = ['channel' => 'cash', 'cash_register_id' => $this->registerId, 'device_id' => $this->deviceId];
        $pay = $this->request('POST', $method);
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1 WHERE id = ?')->execute([$this->otherSupplierId]);
        $foreign = $pay->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        $otherCashier = $pay->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->userId + 1])
            ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(1, 'Superadmin', 'superadmin', true, [], 'superadmin'));
        self::assertSame(404, $action->authorize($foreign, new Psr7Response(), $args)->getStatusCode());
        self::assertSame(404, $action->authorize($otherCashier, new Psr7Response(), $args)->getStatusCode());
        self::assertSame(403, $action->authorize($pay->withAttribute('auth.effective_role', $cashier), new Psr7Response(), $args)->getStatusCode());

        $late = $this->json($action->quote($request, new Psr7Response()));
        $authorized = $action->authorize($pay, new Psr7Response(), $args);
        self::assertSame(200, $authorized->getStatusCode(), (string) $authorized->getBody());
        self::assertSame('97.00', $this->json($authorized)['amount']);
        $this->clock->modify('+11 minutes');
        $expired = $action->authorize($pay, new Psr7Response(), ['quote' => $late['token']]);
        self::assertSame(409, $expired->getStatusCode());
        self::assertSame('pos_price_quote_expired', $this->json($expired)['error']['code']);
        $afterExpiry = $action->complete($this->request('POST', [
            'received_at' => '2026-11-02T10:11:00+01:00', 'received_amount' => '100.00',
        ]), new Psr7Response(), $args);
        self::assertSame(409, $afterExpiry->getStatusCode());
        self::assertSame(0, $this->rows('payment_events'));

        $receivedEarlier = $action->complete($this->request('POST', [
            'received_at' => '2026-11-02T10:01:00+01:00', 'received_amount' => '100.00',
        ]), new Psr7Response(), $args);
        self::assertSame(201, $receivedEarlier->getStatusCode(), (string) $receivedEarlier->getBody());
        $receipt = $this->json($receivedEarlier);
        self::assertSame('97.00', $receipt['payment']['amount']);
        self::assertSame('3.00', $receipt['payment']['change_amount']);
        self::assertNotNull($receipt['cash_document']);
        self::assertSame('confirmed', $receipt['states']['eet']);
        self::assertSame(1, $this->rows('payment_events'));
    }

    public function testTwoWorkersCompleteOnePricedReceipt(): void
    {
        [$item, $level] = $this->posPricingFixture();
        $action = $this->container->get(\MyInvoice\Action\Mobile\PosPriceQuotesAction::class);
        $quote = $this->json($action->quote($this->request('POST', [
            'price_level_id' => $level,
            'items' => [['stock_item_id' => $item, 'quantity' => '1.000', 'key' => 'one']],
        ]), new Psr7Response()));
        $args = ['quote' => $quote['token']];
        $authorization = $action->authorize($this->request('POST', [
            'channel' => 'card_terminal', 'device_id' => $this->deviceId,
        ]), new Psr7Response(), $args);
        self::assertSame(200, $authorization->getStatusCode(), (string) $authorization->getBody());

        $directory = sys_get_temp_dir() . '/myucto-pos-pricing-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));
        $worker = dirname(__DIR__, 2) . '/Support/PosPricedReceiptWorker.php';
        $start = $directory . '/start';
        $processes = [];
        try {
            for ($i = 0; $i < 2; ++$i) {
                $process = proc_open([PHP_BINARY, $worker, (string) $this->supplierId, (string) $this->userId,
                    $quote['token'], $directory . '/ready-' . $i, $start],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }
            $deadline = microtime(true) + 8;
            while (microtime(true) < $deadline && (!is_file($directory . '/ready-0') || !is_file($directory . '/ready-1'))) {
                usleep(10000);
            }
            self::assertFileExists($directory . '/ready-0');
            self::assertFileExists($directory . '/ready-1');
            touch($start);
            $receipts = [];
            $statuses = [];
            foreach ($processes as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $error);
                $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                $statuses[] = $result['status'];
                $receipts[] = $result['body']['receipt_id'] ?? null;
            }
            sort($statuses);
            self::assertSame([200, 201], $statuses);
            self::assertNotNull($receipts[0]);
            self::assertSame($receipts[0], $receipts[1]);
            self::assertSame(1, $this->rows('quick_receipts'));
            self::assertSame(1, $this->rows('payment_events'));
        } finally {
            foreach ($processes as [$process, $pipes]) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
            }
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function posPricingFixture(): array
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouse = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'CENOVA', 'name' => 'Syntetický sklad', 'is_default' => true, 'is_active' => true,
        ]);
        $vat = (int) $this->scalar("SELECT id FROM vat_rates WHERE code = 'CZ-21' LIMIT 1", []);
        $item = $this->container->get(StockItemRepository::class)->insert($this->supplierId, [
            'sku' => 'CENA', 'name' => 'Zboží v cenové hladině', 'unit' => 'ks', 'sale_price_without_vat' => '100',
            'vat_rate_id' => $vat,
        ]);
        $level = $this->container->get(\MyInvoice\Repository\StockPriceLevelRepository::class)->insert($this->supplierId, [
            'code' => 'SLEVA', 'name' => 'Zaměstnanecká sleva', 'default_discount_pct' => '20',
            'is_active' => true, 'display_order' => 0,
        ]);
        $documents = $this->container->get(StockDocumentService::class);
        $purchase = $documents->create($this->supplierId, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
            'description' => 'Příjem zboží pro ověření hladiny',
            'lines' => [['stock_item_id' => $item, 'qty' => '10.000', 'unit_cost' => '40.000000']],
        ], $this->userId);
        $documents->post($this->supplierId, (int) $purchase['id'], $this->userId);
        return [$item, $level, $warehouse];
    }

    public function testDeviceWarehouseIssuesFromItsFifoLayersAndReturnsToOriginalWarehouseAfterReassignment(): void
    {
        [$base, $branch, $item] = $this->posWarehouseFixture();
        $sale = $this->post(['channel' => 'card_terminal', 'device_id' => $this->deviceId,
            'items' => [['stock_item_id' => $item, 'quantity' => '2', 'unit_price' => '121', 'vat_rate' => 21]]],
            'pos-device-branch-fifo');
        self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
        $receipt = $this->json($sale);
        self::assertSame($branch, (int) $this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?', [$receipt['invoice']['id']]));
        $db = $this->db->pdo();
        $fifo = $db->prepare('SELECT m.value_c
            FROM stock_fifo_movements m
            JOIN stock_document_lines l ON l.id = m.stock_document_line_id AND l.supplier_id = m.supplier_id
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = m.supplier_id
            WHERE d.supplier_id = ? AND d.invoice_id = ? AND d.warehouse_id = ?
            ORDER BY m.id');
        $fifo->execute([$this->supplierId, $receipt['invoice']['id'], $branch]);
        self::assertSame([4000, 6000], array_map('intval', $fifo->fetchAll(PDO::FETCH_COLUMN)));
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(10000, $levels->current($this->supplierId, $base, $item)['qtyT']);
        self::assertSame(2000, $levels->current($this->supplierId, $branch, $item)['qtyT']);

        $this->assignPosWarehouse($base);
        $returns = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $receipt['receipt_id']];
        $detail = $this->json($returns->detail($this->request('GET'), new Psr7Response(), $args));
        $returnRequest = $this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1.000']], 'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-device-warehouse-return']);
        $this->assertPosRefundPaid($returns, $args, $returnRequest, '121.00');
        $credit = $this->json($returns->prepare($returnRequest, new Psr7Response(), $args));
        $fifo->execute([$this->supplierId, $credit['invoice_id'], $branch]);
        self::assertSame([4000], array_map('intval', $fifo->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame(10000, $levels->current($this->supplierId, $base, $item)['qtyT']);
        self::assertSame(3000, $levels->current($this->supplierId, $branch, $item)['qtyT']);
    }

    public function testSalesReportWarehouseFilterUsesActualMovementAfterDeviceReassignment(): void
    {
        [$base, $branch, $item] = $this->posWarehouseFixture();
        $body = ['channel' => 'card_terminal', 'device_id' => $this->deviceId,
            'items' => [['stock_item_id' => $item, 'quantity' => '1', 'unit_price' => '121', 'vat_rate' => 21]]];
        self::assertSame(201, $this->post($body, 'pos-report-branch-warehouse')->getStatusCode());
        $this->assignPosWarehouse($base);
        self::assertSame(201, $this->post($body, 'pos-report-base-warehouse')->getStatusCode());

        $action = $this->container->get(PosSalesReportAction::class);
        $query = ['from' => '2026-11-02', 'to' => '2026-11-02', 'warehouse_id' => (string) $branch];
        $request = $this->request('GET', query: $query);
        $filtered = $this->json($action($request, new Psr7Response()));
        self::assertSame('121.00', $filtered['totals']['net_total']);
        self::assertSame(1, $filtered['pagination']['total']);
        self::assertSame($branch, $filtered['filters']['warehouse_id']);
        self::assertContains($base, array_column($filtered['lookups']['warehouses'], 'id'));
        self::assertContains($branch, array_column($filtered['lookups']['warehouses'], 'id'));
        $restricted = $request->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(
            0, 'Čtení dokladů', 'staff', true, ['invoices' => \MyInvoice\Security\AccessLevel::READ->value],
        ));
        self::assertSame(403, $action($restricted, new Psr7Response())->getStatusCode());
        unset($query['warehouse_id']);
        $plainReport = $this->json($action($restricted->withQueryParams($query), new Psr7Response()));
        self::assertSame(2, $plainReport['pagination']['total']);
        self::assertSame([], $plainReport['lookups']['warehouses']);
    }

    public function testOfflineWarehouseLeasePinsTheBranchAndUnverifiableBindingLeavesMoneyPending(): void
    {
        [$base, $branch, $item] = $this->posWarehouseFixture();
        $warehouses = $this->container->get(\MyInvoice\Service\Mobile\PosStockWarehouses::class);
        $lease = $warehouses->lease($this->supplierId, $this->userId, $this->deviceId, $branch);
        $foreign = $warehouses->lease($this->supplierId, $this->userId + 1, $this->deviceId, $base);
        $this->assignPosWarehouse($base);
        $body = [
            'channel' => 'cash', 'device_id' => $this->deviceId, 'cash_register_id' => $this->registerId,
            'deferred_cash' => true, 'payment_received' => true, 'confirmed_amount' => '121.00', 'received_amount' => '150.00',
            'received_at' => '2026-11-02T10:00:00+01:00',
            'items' => [['stock_item_id' => $item, 'quantity' => '1', 'unit_price' => '121', 'vat_rate' => 21]],
        ];
        $good = $this->post($body + ['stock_warehouse_token' => $lease['stock_warehouse_token']], 'offline-bound-warehouse');
        self::assertSame(201, $good->getStatusCode(), (string) $good->getBody());
        $sold = $this->json($good);
        self::assertSame($branch, (int) $this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?', [$sold['invoice']['id']]));

        $unverified = $this->post($body + ['stock_warehouse_token' => $foreign['stock_warehouse_token']], 'offline-unverified-warehouse');
        self::assertSame(201, $unverified->getStatusCode(), (string) $unverified->getBody());
        $pending = $this->json($unverified);
        self::assertNull($pending['invoice']);
        self::assertSame('pos_stock_warehouse_context', $pending['document_issue']['code']);
        self::assertSame('121.00', $pending['payment']['amount']);
        $attempt = $this->post($body + ['resume_receipt_id' => $pending['receipt_id']], 'offline-unverified-warehouse-resume');
        self::assertSame(409, $attempt->getStatusCode(), (string) $attempt->getBody());
        self::assertSame(2, $this->rows('payment_events'));
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(3000, $levels->current($this->supplierId, $branch, $item)['qtyT']);
        self::assertSame(10000, $levels->current($this->supplierId, $base, $item)['qtyT']);
    }

    public function testInvalidMappedWarehouseKeepsVerifiedPaymentAndCanRecoverOnlyItsOriginalIssue(): void
    {
        [$base, $branch, $item] = $this->posWarehouseFixture();
        $this->container->get(WarehouseRepository::class)->deactivate($this->supplierId, $branch);
        $body = [
            'channel' => 'card_terminal', 'device_id' => $this->deviceId,
            'items' => [['stock_item_id' => $item, 'quantity' => '1', 'unit_price' => '121', 'vat_rate' => 21]],
        ];
        $unpaid = $this->post($body, 'inactive-mapped-warehouse-before-sale');
        self::assertSame(409, $unpaid->getStatusCode(), (string) $unpaid->getBody());
        self::assertSame(0, $this->rows('payment_events'));
        $body += ['payment_received' => true, 'confirmed_amount' => '121.00', 'received_at' => '2026-11-02T10:00:00+01:00'];
        $paid = $this->post($body, 'inactive-mapped-warehouse-confirmed');
        self::assertSame(201, $paid->getStatusCode(), (string) $paid->getBody());
        $pending = $this->json($paid);
        self::assertSame('pos_stock_warehouse_unavailable', $pending['document_issue']['code']);
        self::assertNull($pending['invoice']);
        self::assertSame($branch, (int) $this->scalar('SELECT stock_warehouse_id FROM quick_receipts WHERE id = ?', [$pending['receipt_id']]));
        $this->assignPosWarehouse($base);
        $resume = $body + ['resume_receipt_id' => $pending['receipt_id']];
        self::assertSame(409, $this->post($resume, 'inactive-mapped-warehouse-resume')->getStatusCode());

        $this->db->pdo()->prepare('UPDATE warehouses SET is_active = 1 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $branch]);
        $recovered = $this->post($resume, 'inactive-mapped-warehouse-resume');
        self::assertSame(201, $recovered->getStatusCode(), (string) $recovered->getBody());
        $done = $this->json($recovered);
        self::assertSame($branch, (int) $this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?', [$done['invoice']['id']]));
        self::assertSame(1, $this->rows('payment_events'));
    }

    public function testNonStockedCatalogServiceSellsWithoutAnActiveDeviceWarehouse(): void
    {
        [, $branch] = $this->posWarehouseFixture();
        $service = $this->container->get(StockItemRepository::class)->insert($this->supplierId, [
            'sku' => 'SLUZBA', 'name' => 'Syntetická služba', 'item_type' => 'service',
        ]);
        $this->container->get(WarehouseRepository::class)->deactivate($this->supplierId, $branch);
        $response = $this->post(['channel' => 'card_terminal', 'device_id' => $this->deviceId,
            'items' => [['stock_item_id' => $service, 'quantity' => '1', 'unit_price' => '121', 'vat_rate' => 21]]],
            'pos-non-stock-warehouse');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $receipt = $this->json($response);
        self::assertSame('paid', $receipt['states']['document']);
        self::assertNull($this->scalar('SELECT warehouse_id FROM invoice_items WHERE invoice_id = ?', [$receipt['invoice']['id']]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM stock_documents WHERE invoice_id = ?', [$receipt['invoice']['id']]));
        self::assertSame(1, $this->rows('payment_events'));
    }

    private function posWarehouseFixture(): array
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouses = $this->container->get(WarehouseRepository::class);
        $base = $warehouses->insert($this->supplierId, ['code' => 'HLAVNI', 'name' => 'Hlavní sklad', 'is_default' => true]);
        $branch = $warehouses->insert($this->supplierId, ['code' => 'POBOCKA', 'name' => 'Pobočkový sklad']);
        $item = $this->container->get(StockItemRepository::class)->insert($this->supplierId, ['sku' => 'POB', 'name' => 'Syntetické pobočkové zboží']);
        $this->db->pdo()->prepare("UPDATE supplier SET stock_fifo_from = '2026-11-01', stock_fifo_opening_basis = 'book' WHERE id = ?")
            ->execute([$this->supplierId]);
        $documents = $this->container->get(StockDocumentService::class);
        foreach ([[$base, '10', '100'], [$branch, '1', '40'], [$branch, '3', '60']] as [$warehouse, $count, $price]) {
            $receipt = $documents->create($this->supplierId, [
                'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
                'description' => 'Příjem zboží do ověřovaného skladu',
                'lines' => [['stock_item_id' => $item, 'qty' => $count, 'unit_cost' => $price]],
            ], $this->userId);
            $documents->post($this->supplierId, (int) $receipt['id'], $this->userId);
        }
        $this->assignPosWarehouse($branch);
        return [$base, $branch, $item];
    }

    private function assignPosWarehouse(?int $warehouseId): void
    {
        $this->db->pdo()->prepare('UPDATE eet_devices SET stock_warehouse_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$warehouseId, $this->supplierId, $this->deviceId]);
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

    public function testPosSalesReportSeparatesPaidSalesAndReturnsByDeviceAndOriginalStation(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO eet_units (supplier_id, unit_number, name, kind, valid_from)
            VALUES (?, 13, 'Druhá provozovna', 'premises', '2026-01-01')")->execute([$this->supplierId]);
        $secondUnit = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO eet_devices (supplier_id, unit_id, code, name, cash_register_id)
            VALUES (?, ?, 'REPORT-B', 'Druhý terminál', ?)")->execute([$this->supplierId, $secondUnit, $this->registerId]);
        $secondDevice = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE supplier SET allow_refund_invoices = 1 WHERE id = ?')->execute([$this->supplierId]);

        $cash = $this->post($this->cashBody(), 'report-sale-cash');
        self::assertSame(201, $cash->getStatusCode(), (string) $cash->getBody());
        $original = $this->json($cash);
        $card = $this->post(['device_id' => $secondDevice, 'channel' => 'card_terminal'] + $this->cashBody(withReceived: false),
            'report-sale-card');
        self::assertSame(201, $card->getStatusCode(), (string) $card->getBody());

        $pending = $this->prepareQrReceipt('report-qr-pending');
        $command = $this->container->get(\MyInvoice\Service\Eet\EetPaymentCommand::class);
        $confirmed = $command->confirmIntent($this->supplierId, $this->userId, $pending['payment']['intent']['public_id'], 'report-qr-unmatched', []);
        self::assertSame('operator_confirmed', $confirmed['payment_order_status']);
        self::assertSame('pending', $confirmed['bank_verification_status']);

        $returns = $this->container->get(PosReceiptReturnAction::class);
        $receiptPath = ['id' => (string) $original['receipt_id']];
        $detail = $this->json($returns->detail($this->request('GET'), new Psr7Response(), $receiptPath));
        $draft = $this->json($returns->prepare($this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1']],
            'channel' => 'cash', 'cash_register_id' => $this->registerId,
        ], ['Idempotency-Key' => 'report-return-prepare']), new Psr7Response(), $receiptPath));
        self::assertSame('draft', $draft['status']);

        $action = $this->container->get(PosSalesReportAction::class);
        $params = ['from' => '2026-11-02', 'to' => '2026-11-02', 'per_page' => '1'];
        $base = $this->request('GET', query: $params);
        $response = $action($base, new Psr7Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $before = $this->json($response);
        self::assertSame(['sales_count' => 2, 'return_count' => 0, 'sales_total' => '596.00',
            'returns_total' => '0.00', 'net_total' => '596.00'], $before['totals']);
        self::assertCount(1, $before['items']);
        self::assertSame(2, $before['pagination']['pages']);

        $paid = $returns->complete($this->request('POST', ['device_id' => $secondDevice]), new Psr7Response(),
            $receiptPath + ['credit' => (string) $draft['invoice_id']]);
        self::assertSame(200, $paid->getStatusCode(), (string) $paid->getBody());

        $firstStation = $this->json($action($base->withQueryParams($params + ['device_id' => (string) $this->deviceId,
            'include_margin' => '1']), new Psr7Response()));
        self::assertSame(['sales_count' => 1, 'return_count' => 1, 'sales_total' => '298.00',
            'returns_total' => '121.00', 'net_total' => '177.00'], $firstStation['totals']);
        self::assertSame('return', $firstStation['items'][0]['kind']);
        self::assertSame($this->deviceId, $firstStation['items'][0]['device_id']);
        self::assertSame('fifo_disabled', $firstStation['margin']['reason']);

        $secondStation = $this->json($action($base->withQueryParams($params + ['unit_id' => (string) $secondUnit]),
            new Psr7Response()));
        self::assertSame('298.00', $secondStation['totals']['net_total']);
        self::assertSame('card_terminal', $secondStation['channels'][0]['channel']);
        self::assertSame('Druhá provozovna', $secondStation['stations'][0]['unit_name']);
        self::assertSame($secondDevice, $secondStation['items'][0]['device_id']);
        $next = $this->json($action($base->withQueryParams($params + ['page' => '2']), new Psr7Response()));
        self::assertSame(2, $next['pagination']['page']);
        self::assertSame(3, $next['pagination']['total']);
        self::assertSame('sale', $next['items'][0]['kind']);

        $foreign = $base->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId);
        $foreignReport = $this->json($action($foreign, new Psr7Response()));
        self::assertSame(0, $foreignReport['pagination']['total']);
        self::assertSame([], $foreignReport['lookups']['devices']);
        $token = $base->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer');
        self::assertSame(403, $action($token, new Psr7Response())->getStatusCode());
        $invalid = $base->withQueryParams(['from' => '2026-11-02', 'to' => '2028-11-02']);
        self::assertSame(422, $action($invalid, new Psr7Response())->getStatusCode());
    }

    public function testPosSalesReportUsesPaymentDateAndDeduplicatesRepairedQuickReceipt(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplierId]);
        $pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2026, '2026-01-01', '2026-12-31', 'closed')")->execute([$this->supplierId]);
        $body = $this->cashBody();
        $payment = $this->post(['payment_received' => true, 'confirmed_amount' => '298.00',
            'received_at' => '2026-11-01T22:35:00+01:00'] + $body, 'report-failed-receipt');
        self::assertSame(201, $payment->getStatusCode(), (string) $payment->getBody());
        $pending = $this->json($payment);
        self::assertSame('period_closed', $pending['document_issue']['code']);

        $action = $this->container->get(PosSalesReportAction::class);
        $date = ['from' => '2026-11-01', 'to' => '2026-11-01'];
        $query = $this->request('GET', query: $date);
        self::assertSame('0.00', $this->json($action($query, new Psr7Response()))['totals']['sales_total']);
        $pdo->prepare("UPDATE accounting_periods SET status = 'open' WHERE supplier_id = ?")->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\DocumentLockService::class)->reset();
        $repair = $this->post(['resume_receipt_id' => $pending['receipt_id']] + $body, 'report-repaired-receipt');
        self::assertSame(201, $repair->getStatusCode(), (string) $repair->getBody());
        self::assertSame(2, $this->rows('quick_receipts'));
        $report = $this->json($action($query, new Psr7Response()));
        self::assertSame(1, $report['totals']['sales_count']);
        self::assertSame('298.00', $report['totals']['sales_total']);
        self::assertSame($pending['receipt_id'], $report['items'][0]['receipt_id']);
        self::assertSame('2026-11-01', $report['items'][0]['date']);
        $nextDay = $query->withQueryParams(['from' => '2026-11-02', 'to' => '2026-11-02']);
        self::assertSame('0.00', $this->json($action($nextDay, new Psr7Response()))['totals']['sales_total']);
    }

    public function testPosSalesReportCountsSplitReceiptOnceAndEachTenderAtItsActualAmount(): void
    {
        $split = $this->post([
            'cash_register_id' => $this->registerId,
            'payment_received' => true,
            'confirmed_amount' => '298.00',
            'received_at' => '2026-11-02T09:50:00+01:00',
            'payment_parts' => ['cash' => '100.00', 'card_terminal' => '198.00'],
        ] + $this->cashBody(), 'report-real-split');
        self::assertSame(201, $split->getStatusCode(), (string) $split->getBody());
        $receiptId = $this->json($split)['receipt_id'];
        $action = $this->container->get(PosSalesReportAction::class);
        $query = $this->request('GET', query: ['from' => '2026-11-02', 'to' => '2026-11-02']);
        $report = $this->json($action($query, new Psr7Response()));
        self::assertSame(1, $report['totals']['sales_count']);
        self::assertSame('298.00', $report['totals']['sales_total']);
        $channels = array_column($report['channels'], 'sales_total', 'channel');
        self::assertSame('100.00', $channels['cash']);
        self::assertSame('198.00', $channels['card_terminal']);
        self::assertSame(1, $report['pagination']['total']);
        self::assertSame(1, $report['stations'][0]['sales_count']);
        self::assertSame('split', $report['items'][0]['channel']);
        self::assertSame('298.00', $report['items'][0]['amount']);
        self::assertSame($receiptId, $report['items'][0]['receipt_id']);
    }


    public function testPosRejectsDirectVirtualSetAndIdentifiesItWhenScanning(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 0 WHERE id = ?')
            ->execute([$this->supplierId]);
        $repo = $this->container->get(StockItemRepository::class);
        $ingredient = $repo->insert($this->supplierId, [
            'sku' => 'GASTRO-INGREDIENT', 'name' => 'Syntetická surovina', 'item_type' => 'goods', 'unit' => 'kg', 'is_active' => true,
        ]);
        $set = $repo->insert($this->supplierId, [
            'sku' => 'GASTRO-VIRTUAL', 'name' => 'Syntetická receptura', 'item_type' => 'product', 'unit' => 'ks', 'is_active' => true,
        ]);
        $this->db->pdo()->prepare('UPDATE stock_items SET is_stocked = 0 WHERE id = ?')->execute([$set]);
        $this->container->get(\MyInvoice\Service\Eshop\Sets\ProductSetService::class)
            ->save($this->supplierId, $set, 0, ['components' => [['item_id' => $ingredient, 'quantity' => '0.5']]]);
        $browser = $this->container->get(\MyInvoice\Action\Stock\StockItemAction::class);
        $scan = $browser->scan($this->request('GET', query: ['code' => 'GASTRO-VIRTUAL']), new Psr7Response());
        self::assertSame(200, $scan->getStatusCode(), (string) $scan->getBody());
        self::assertTrue($this->json($scan)[0]['is_set']);
        $search = $browser->search($this->request('GET', query: ['q' => 'GASTRO-VIRTUAL']), new Psr7Response());
        self::assertSame(200, $search->getStatusCode(), (string) $search->getBody());
        self::assertTrue($this->json($search)[0]['is_set']);
        $response = $this->post(['channel' => 'cash', 'items' => [[
            'stock_item_id' => $set, 'quantity' => 1, 'unit_price' => '121', 'vat_rate' => 21, 'prices_include_vat' => true,
        ]]], 'pos-virtual-rejected');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('receipt_virtual_set_requires_assembly', $this->json($response)['error']['code']);
        self::assertSame(0, $this->rows('quick_receipts'));
        self::assertSame(0, $this->rows('payment_events'));
    }

    public function testPosSellsAndPartiallyRefundsExactWeightAtSubCentUnitPrice(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouse = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'VAHA', 'name' => 'Syntetický sklad váženého zboží', 'is_default' => true, 'is_active' => true,
        ]);
        $item = $this->container->get(StockItemRepository::class)->insert($this->supplierId, [
            'sku' => 'SYR-G', 'name' => 'Vážený sýr', 'unit' => 'g', 'sale_price_without_vat' => '0.145',
        ]);
        $documents = $this->container->get(StockDocumentService::class);
        $receipt = $documents->create($this->supplierId, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
            'description' => 'Příjem váženého sýra',
            'lines' => [['stock_item_id' => $item, 'qty' => '1000.000', 'unit_cost' => '0.080000']],
        ], $this->userId);
        $documents->post($this->supplierId, $receipt['id'], $this->userId);

        $this->container->get(\MyInvoice\Service\Stock\PosWeightedBarcodes::class)
            ->add($this->supplierId, '28', '0042', 'SYR-G', false);
        $scanner = $this->container->get(\MyInvoice\Action\Stock\StockItemAction::class);
        $scan = $scanner->scan($this->request('GET', query: ['code' => '2800420003753', 'pos_weighted' => '1']), new Psr7Response());
        self::assertSame(200, $scan->getStatusCode(), (string) $scan->getBody());
        $scanned = $this->json($scan)[0];
        self::assertSame('375', $scanned['scan_quantity']);
        self::assertSame('0.145', $scanned['effective_price']);

        $sale = $this->post([
            'channel' => 'card_terminal', 'payment_received' => true, 'confirmed_amount' => '65.79',
            'received_at' => '2026-11-02T09:59:00+01:00',
            'items' => [[
                'stock_item_id' => $scanned['id'], 'unit' => $scanned['unit'], 'quantity' => $scanned['scan_quantity'],
                'unit_price' => '0.17545', 'vat_rate' => 21, 'prices_include_vat' => true,
            ]],
        ], 'pos-weighed-gram');
        self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
        $result = $this->json($sale);
        self::assertNull($result['document_issue'] ?? null, (string) $sale->getBody());
        self::assertSame('65.79', $result['payment']['amount']);
        $levels = $this->container->get(StockLevelService::class);
        self::assertSame(625000, $levels->current($this->supplierId, $warehouse, $item)['qtyT']);

        $action = $this->container->get(PosReceiptReturnAction::class);
        $args = ['id' => (string) $result['receipt_id']];
        $detail = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
        $this->assertPosRefundPaid($action, $args, $this->request('POST', [
            'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '125.000']], 'channel' => 'bank_transfer',
        ], ['Idempotency-Key' => 'pos-weighed-gram-return']), '21.93');
        $level = $levels->current($this->supplierId, $warehouse, $item);
        self::assertSame(750000, $level['qtyT']);
        self::assertSame(6000, $level['valueC']);
    }

    public function testPosSellsAnAssembledMenuProductAndPartiallyReturnsItAtOriginalCost(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET stock_enabled = 1, stock_auto_issue = 1 WHERE id = ?')
            ->execute([$this->supplierId]);
        $warehouse = $this->container->get(WarehouseRepository::class)->insert($this->supplierId, [
            'code' => 'GASTRO-TEST', 'name' => 'Syntetický sklad', 'is_default' => true, 'is_active' => true,
        ]);
        $repo = $this->container->get(StockItemRepository::class);
        $product = $repo->insert($this->supplierId, [
            'sku' => 'MENU-ZELENINA', 'name' => 'Syntetické zeleninové menu', 'item_type' => 'product', 'unit' => 'ks', 'is_active' => true,
        ]);
        $ingredient = $repo->insert($this->supplierId, [
            'sku' => 'MENU-SUROVINA', 'name' => 'Syntetická surovina', 'item_type' => 'goods', 'unit' => 'kg', 'is_active' => true,
        ]);
        $documents = $this->container->get(StockDocumentService::class);
        $source = $documents->create($this->supplierId, [
            'doc_type' => 'receipt', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2026-11-01',
            'description' => 'Syntetický příjem surovin',
            'lines' => [['stock_item_id' => $ingredient, 'qty' => '10.000', 'unit_cost' => '20.000000']],
        ], $this->userId);
        $documents->post($this->supplierId, (int) $source['id'], $this->userId);
        $assembly = $this->container->get(\MyInvoice\Service\Eshop\Sets\ProductAssemblyService::class)->create(
            $this->supplierId,
            [
                'operation_key' => 'pos-gastro-test-assembly',
                'stock_item_id' => $product,
                'warehouse_id' => $warehouse,
                'doc_date' => '2026-11-02',
                'quantity' => '3',
                'definition' => ['components' => [['item_id' => $ingredient, 'quantity' => '0.500']]],
            ],
            $this->userId,
        );
        try {
            $levels = $this->container->get(StockLevelService::class);
            self::assertSame('30.00', $assembly['value_total']);
            self::assertSame(8500, $levels->current($this->supplierId, $warehouse, $ingredient)['qtyT']);
            self::assertSame(3000, $levels->current($this->supplierId, $warehouse, $product)['qtyT']);

            $sale = $this->post(['channel' => 'cash', 'items' => [[
                'stock_item_id' => $product, 'quantity' => 2, 'unit_price' => '121', 'vat_rate' => 21, 'prices_include_vat' => true,
            ]]], 'pos-gastro-product');
            self::assertSame(201, $sale->getStatusCode(), (string) $sale->getBody());
            self::assertSame(1000, $levels->current($this->supplierId, $warehouse, $product)['qtyT']);
            self::assertSame(8500, $levels->current($this->supplierId, $warehouse, $ingredient)['qtyT']);

            $action = $this->container->get(PosReceiptReturnAction::class);
            $args = ['id' => (string) $this->json($sale)['receipt_id']];
            $detail = $this->json($action->detail($this->request('GET'), new Psr7Response(), $args));
            $this->assertPosRefundPaid($action, $args, $this->request('POST', [
                'items' => [['id' => $detail['items'][0]['id'], 'quantity' => '1.000']], 'channel' => 'bank_transfer',
            ], ['Idempotency-Key' => 'pos-gastro-product-return']), '121.00');

            $level = $levels->current($this->supplierId, $warehouse, $product);
            self::assertSame(2000, $level['qtyT']);
            self::assertSame(2000, $level['valueC']);
            self::assertSame(8500, $levels->current($this->supplierId, $warehouse, $ingredient)['qtyT']);
        } finally {
            $this->db->pdo()->prepare('DELETE FROM product_assemblies WHERE supplier_id = ? AND id = ?')
                ->execute([$this->supplierId, $assembly['id']]);
        }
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
