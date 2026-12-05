<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Eet;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\ApiVersionRewriteMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\PermissionMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Routes;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Clock\MockClock;

#[Group('integration')]
final class EetPaymentHistoryTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const LIST = '/api/eet/payments';
    private const SUMMARY = '/api/eet/payments/summary';
    private const DAY = '2026-03-29';
    private const POK = 'SYNTHETIC-EET-POK';

    private PDO $pdo;
    private ContainerInterface $container;
    private App $app;
    private int $company;
    private int $otherCompany;
    private int $reader;
    private string $readerSession;
    private int $unit;
    private int $device;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje, test vyžaduje testovací databázi.');
        }

        $container = Bootstrap::buildContainer();
        $container->set(ClockInterface::class, new MockClock('2026-03-28T23:30:00+00:00'));
        $this->container = $container;
        $this->pdo = $container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);

        $this->pdo->beginTransaction();
        $this->company = $this->createIsolatedSupplier($this->pdo, $source);
        $this->otherCompany = $this->createIsolatedSupplier($this->pdo, $source);
        $this->reader = $this->user(1);
        $this->readerSession = $this->session($this->reader);
        $this->pdo->prepare("INSERT INTO eet_units (supplier_id, unit_number, name, kind, valid_from)
            VALUES (?, 1, 'Testovací provozovna', 'premises', '2026-01-01')")->execute([$this->company]);
        $this->unit = (int) $this->pdo->lastInsertId();
        $this->device = $this->device('TEST-A');
        $this->pdo->prepare("INSERT INTO eet_settings (supplier_id, enabled, regime) VALUES (?, 0, 'eet_off')")
            ->execute([$this->company]);

        AppFactory::setContainer($container);
        $this->app = AppFactory::create();
        Routes::register($this->app);
        $this->app->addRoutingMiddleware();
        $this->app->add(ApiScopeMiddleware::class);
        $this->app->add(PermissionMiddleware::class);
        $this->app->add(SupplierScopeMiddleware::class);
        $this->app->add(AuthMiddleware::class);
        $this->app->add(new ApiVersionRewriteMiddleware());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testListsOnlyReceivedInPersonPaymentsAndRefundsRegardlessOfEetDecision(): void
    {
        $alternateDevice = $this->device('TEST-B');
        $invoiceNumber = '9085010001';
        $invoice = $this->invoice($this->company, $invoiceNumber);
        $cashNumber = 'TEST-PPD-501-1';
        $cashDocument = $this->cashDocument($this->company, $cashNumber);
        $refundNumber = 'TEST-VPD-501-1';
        $refundDocument = $this->cashDocument($this->company, $refundNumber, 'out');

        $cash = $this->event([
            'received_at' => self::DAY . ' 08:00:00', 'invoice_id' => $invoice, 'amount' => '120.30',
            'eet_decision' => 'required', 'payment_method' => 'cash',
        ]);
        $record = $this->record($this->company, $cash['id'], 'confirmed', self::POK);
        $card = $this->event([
            'received_at' => self::DAY . ' 09:00:00', 'device_id' => $alternateDevice, 'origin' => 'cash_document',
            'eet_decision' => 'inactive', 'channel' => 'card_terminal', 'contact_context' => 'on_premises',
        ]);
        $this->allocateCashDocument($this->company, $card['id'], $cashDocument);
        $qr = $this->event([
            'ordered_at' => self::DAY . ' 10:00:00', 'recorded_at' => '2026-03-30 00:01:00',
            'payment_order_status' => 'operator_confirmed', 'origin' => 'payment_intent',
            'channel' => 'qr_in_person', 'contact_context' => 'in_vehicle', 'eet_decision' => 'unknown',
        ]);
        $refund = $this->event([
            'received_at' => self::DAY . ' 11:00:00', 'kind' => 'refund', 'origin' => 'correction',
            'amount' => '-250.00', 'original_currency' => 'EUR', 'original_amount' => '-10.10',
            'corrects_event_id' => $cash['id'], 'eet_decision' => 'required', 'invoice_id' => $invoice,
        ]);
        $this->allocateCashDocument($this->company, $refund['id'], $refundDocument, '-250.00');

        $this->event(['origin' => 'bank_reconciliation']);
        $this->event(['kind' => 'intent', 'origin' => 'payment_intent']);
        $this->event(['origin' => 'payment_intent', 'payment_order_status' => 'initiated']);
        $this->event(['payment_order_status' => 'failed']);
        $this->event(['channel' => 'card_online', 'contact_context' => 'remote']);
        $this->event(['supplier_id' => $this->otherCompany, 'device_id' => null, 'unit_id' => null]);

        $page = $this->get(self::LIST, ['from' => self::DAY, 'to' => self::DAY]);
        self::assertSame([$refund['uuid'], $qr['uuid'], $card['uuid'], $cash['uuid']], array_column($page['items'], 'payment_event_id'));
        self::assertNull($page['next_cursor']);
        [$refundItem, $qrItem, $cardItem, $cashItem] = $page['items'];
        self::assertEquals([
            'payment_event_id' => $cash['uuid'], 'kind' => 'payment', 'paid_at' => self::DAY . 'T08:00:00+02:00',
            'amount' => '120.30', 'currency' => 'CZK', 'channel' => 'cash', 'payment_method' => 'cash',
            'device_id' => $this->device, 'unit_id' => $this->unit,
            'document' => ['kind' => 'invoice', 'id' => $invoice, 'number' => $invoiceNumber],
            'corrects_payment_event_id' => null, 'eet_decision' => 'required',
            'eet' => ['record_id' => $record, 'status' => 'confirmed', 'pok' => self::POK],
        ], $cashItem);
        self::assertSame('120.30', $cashItem['amount']);
        self::assertSame('inactive', $cardItem['eet_decision']);
        self::assertNull($cardItem['eet']);
        self::assertEquals(['kind' => 'cash_document', 'id' => $cashDocument, 'number' => $cashNumber], $cardItem['document']);
        self::assertSame('unknown', $qrItem['eet_decision']);
        self::assertSame(self::DAY . 'T10:00:00+02:00', $qrItem['paid_at']);
        self::assertNull($qrItem['document']);
        self::assertNull($qrItem['eet']);
        self::assertSame('refund', $refundItem['kind']);
        self::assertSame('EUR', $refundItem['currency']);
        self::assertSame('-10.10', $refundItem['amount']);
        self::assertSame($cash['uuid'], $refundItem['corrects_payment_event_id']);
        self::assertEquals(['kind' => 'cash_document', 'id' => $refundDocument, 'number' => $refundNumber], $refundItem['document']);

        $filtered = $this->get(self::LIST, ['from' => self::DAY, 'device_id' => $alternateDevice]);
        self::assertSame([$card['uuid']], array_column($filtered['items'], 'payment_event_id'));
    }

    public function testDatesAreInclusivePragueCalendarDaysAndEitherBoundCanSelectOneDay(): void
    {
        $this->event(['recorded_at' => '2026-03-28 23:59:59.999999']);
        $start = $this->event(['recorded_at' => self::DAY . ' 00:00:00']);
        $end = $this->event([
            'ordered_at' => '2026-03-28 23:59:59.999999', 'received_at' => self::DAY . ' 23:59:59.999999',
            'recorded_at' => '2026-03-30 00:00:01',
        ]);
        $next = $this->event(['ordered_at' => self::DAY . ' 23:59:59.999999', 'received_at' => '2026-03-30 00:00:00']);

        foreach ([[], ['from' => self::DAY], ['to' => self::DAY], ['from' => self::DAY, 'to' => self::DAY]] as $query) {
            $list = $this->get(self::LIST, $query);
            self::assertSame([$end['uuid'], $start['uuid']], array_column($list['items'], 'payment_event_id'));
            self::assertEquals(new \DateTimeImmutable(self::DAY . 'T00:00:00+01:00'), new \DateTimeImmutable($list['items'][1]['paid_at']));
            $summary = $this->get(self::SUMMARY, $query);
            self::assertSame(self::DAY, $summary['from']);
            self::assertSame(self::DAY, $summary['to']);
            self::assertSame(2, $summary['count']);
        }

        $twoDays = ['from' => self::DAY, 'to' => '2026-03-30'];
        $list = $this->get(self::LIST, $twoDays);
        self::assertSame([$next['uuid'], $end['uuid'], $start['uuid']], array_column($list['items'], 'payment_event_id'));
        self::assertSame(3, $this->get(self::SUMMARY, $twoDays)['count']);
    }

    public function testCursorKeepsTiedTimestampsAndTheirFractions(): void
    {
        $sameTime = self::DAY . ' 12:00:00.123456';
        $first = $this->event(['received_at' => $sameTime]);
        $earlier = $this->event(['received_at' => self::DAY . ' 12:00:00.123455']);
        $second = $this->event(['received_at' => $sameTime]);
        $newer = $this->event(['received_at' => self::DAY . ' 12:00:00.123457']);
        $query = ['from' => self::DAY, 'limit' => 1];

        foreach ([$newer['uuid'], $second['uuid'], $first['uuid'], $earlier['uuid']] as $expectedId) {
            $page = $this->get(self::LIST, $query);
            self::assertSame([$expectedId], array_column($page['items'], 'payment_event_id'));
            if ($expectedId !== $earlier['uuid']) {
                self::assertIsString($page['next_cursor']);
                self::assertNotSame('', $page['next_cursor']);
                $query['cursor'] = $page['next_cursor'];
            }
        }
        self::assertNull($page['next_cursor']);
    }

    public function testSummaryGroupsSignedTotalsByOriginalCurrencyChannelAndEvidenceStatus(): void
    {
        $alternativeDevice = $this->device('TEST-B');
        $first = $this->event(['amount' => '120.30', 'eet_decision' => 'required']);
        $this->record($this->company, $first['id'], 'confirmed', self::POK);
        $this->event(['amount' => '9.40', 'device_id' => $alternativeDevice, 'channel' => 'card_terminal']);
        $this->event(['amount' => '15.65', 'channel' => 'qr_in_person', 'payment_order_status' => 'operator_confirmed']);
        $euro = $this->event(['amount' => '1250.00', 'original_amount' => '50.25', 'original_currency' => 'EUR']);
        $refund = $this->event([
            'kind' => 'refund', 'origin' => 'correction', 'amount' => '-250.00', 'original_amount' => '-10.10',
            'original_currency' => 'EUR', 'corrects_event_id' => $euro['id'], 'eet_decision' => 'required',
        ]);
        $this->record($this->company, $refund['id'], 'pending', kind: 'correction');
        $this->event(['amount' => '920.00', 'origin' => 'bank_reconciliation']);
        $this->event(['amount' => '960.00', 'kind' => 'intent', 'payment_order_status' => 'initiated']);
        $this->event(['amount' => '990.00', 'contact_context' => 'remote']);

        $summary = $this->get(self::SUMMARY, ['from' => self::DAY]);
        self::assertSame(self::DAY, $summary['from']);
        self::assertSame(self::DAY, $summary['to']);
        self::assertNull($summary['device_id']);
        self::assertSame(5, $summary['count']);
        self::assertEqualsCanonicalizing([
            ['currency' => 'CZK', 'count' => 3, 'total' => '145.35'],
            ['currency' => 'EUR', 'count' => 2, 'total' => '40.15'],
        ], $summary['totals']);
        self::assertSame(['CZK' => '145.35', 'EUR' => '40.15'], $this->totalsByCurrency($summary['totals']));
        self::assertEqualsCanonicalizing([
            ['currency' => 'CZK', 'channel' => 'cash', 'count' => 1, 'total' => '120.30'],
            ['currency' => 'CZK', 'channel' => 'card_terminal', 'count' => 1, 'total' => '9.40'],
            ['currency' => 'CZK', 'channel' => 'qr_in_person', 'count' => 1, 'total' => '15.65'],
            ['currency' => 'EUR', 'channel' => 'cash', 'count' => 2, 'total' => '40.15'],
        ], $summary['by_channel']);
        self::assertEqualsCanonicalizing([
            ['status' => null, 'count' => 3], ['status' => 'confirmed', 'count' => 1], ['status' => 'pending', 'count' => 1],
        ], $summary['by_eet_status']);

        $filtered = $this->get(self::SUMMARY, ['to' => self::DAY, 'device_id' => $alternativeDevice]);
        self::assertSame($alternativeDevice, $filtered['device_id']);
        self::assertSame(1, $filtered['count']);
        self::assertSame(['CZK' => '9.40'], $this->totalsByCurrency($filtered['totals']));
        self::assertEquals([['status' => null, 'count' => 1]], $filtered['by_eet_status']);
    }

    public function testHistoryScopesEveryLinkedDocumentCorrectionAndEetRecordToItsCompany(): void
    {
        $otherInvoice = $this->invoice($this->otherCompany, '9085010012');
        $otherCashDocument = $this->cashDocument($this->otherCompany, 'TEST-PPD-501-OUT');
        $ownCashDocument = $this->cashDocument($this->company, 'TEST-PPD-501-IN');
        $other = $this->event(['supplier_id' => $this->otherCompany, 'device_id' => null, 'unit_id' => null]);
        $own = $this->event(['invoice_id' => $otherInvoice, 'corrects_event_id' => $other['id']]);
        $this->record($this->otherCompany, $own['id'], 'pending');
        $foreignDocument = $this->event(['origin' => 'cash_document']);
        $wrongAllocation = $this->event(['origin' => 'cash_document']);
        $this->allocateCashDocument($this->company, $foreignDocument['id'], $otherCashDocument);
        $this->allocateCashDocument($this->otherCompany, $wrongAllocation['id'], $ownCashDocument);

        $list = $this->get(self::LIST);
        self::assertSame([$wrongAllocation['uuid'], $foreignDocument['uuid'], $own['uuid']], array_column($list['items'], 'payment_event_id'));
        foreach ($list['items'] as $item) {
            self::assertNull($item['document']);
            self::assertNull($item['corrects_payment_event_id']);
            self::assertNull($item['eet']);
        }
        $summary = $this->get(self::SUMMARY);
        self::assertSame(3, $summary['count']);
        self::assertEquals([['status' => null, 'count' => 3]], $summary['by_eet_status']);
    }

    public function testBothRoutesAllowSessionAndReadTokenAndDenyAccessWithoutEetRead(): void
    {
        $this->event();
        $session = $this->readerSession;
        $token = $this->token($this->reader);
        $noRead = $this->user(0);
        $deniedSession = $this->session($noRead);
        $deniedToken = $this->token($noRead);

        foreach ([self::LIST, self::SUMMARY] as $path) {
            $sessionResult = $this->get($path, session: $session);
            self::assertEquals($sessionResult, $this->get(str_replace('/api/', '/api/v1/', $path), token: $token));
            $denied = $this->get($path, session: $deniedSession, status: 403);
            self::assertSame('forbidden_permission', $denied['error']['code']);
            $denied = $this->get($path, token: $deniedToken, status: 403);
            self::assertSame('forbidden_permission', $denied['error']['code']);
            $denied = $this->get($path, session: $session, supplierId: $this->otherCompany, status: 403);
            self::assertSame('forbidden_supplier', $denied['error']['code']);
        }
    }

    public function testInvalidCalendarDateAndCursorReturnValidationErrors(): void
    {
        foreach ([self::LIST, self::SUMMARY] as $path) {
            $this->get($path, ['from' => '2026-02-29'], status: 422);
            $this->get($path, ['from' => '2026-03-30', 'to' => self::DAY], status: 422);
        }
        $this->get(self::LIST, ['cursor' => 'neplatny-kurzor'], status: 422);
    }

    private function user(int $eetAccess): int
    {
        $this->pdo->exec("INSERT INTO roles (name, role_type, is_active) VALUES ('Test historie plateb EET', 'staff', 1)");
        $role = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO role_permissions (role_id, permission_key, access_level) VALUES (?, 'eet', ?)")
            ->execute([$role, $eetAccess]);
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, is_active)
            VALUES (?, 'disabled-test-password', 'Test historie plateb EET', ?, 1)")
            ->execute(['eet-history-' . bin2hex(random_bytes(6)) . '@example.test', $role]);
        $user = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$user, $this->company]);
        return $user;
    }

    private function session(int $user): string
    {
        return $this->container->get(SessionManager::class)->createInTransaction(
            $this->pdo, $this->container->get(SecurityClock::class)->capture($this->pdo),
            $user, '127.0.0.1', 'Test historie plateb EET', SessionAuthContext::legacy(),
        )['token'];
    }

    private function token(int $user): string
    {
        return $this->container->get(ApiTokenService::class)->generateInTransaction(
            $this->pdo, $user, $this->company, 'Test historie plateb EET', 'read', seatGate: false,
        )['plaintext'];
    }

    private function get(
        string $path,
        array $query = [],
        ?string $session = null,
        ?string $token = null,
        ?int $supplierId = null,
        int $status = 200,
    ): array {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://example.test' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withQueryParams($query);
        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        } else {
            $cookie = (string) $this->container->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
            $request = $request->withCookieParams([$cookie => $session ?? $this->readerSession]);
        }
        if ($supplierId !== null) {
            $request = $request->withHeader('X-Supplier-Id', (string) $supplierId);
        }
        $response = $this->app->handle($request);
        $body = (string) $response->getBody();
        self::assertSame($status, $response->getStatusCode(), $body);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function device(string $code): int
    {
        $this->pdo->prepare("INSERT INTO eet_devices (supplier_id, unit_id, code, name) VALUES (?, ?, ?, 'Testovací zařízení')")
            ->execute([$this->company, $this->unit, $code]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array{id:int,uuid:string} */
    private function event(array $overrides = []): array
    {
        $uuid = EetValues::uuid4();
        $this->pdo->prepare('INSERT INTO payment_events (
            public_id, supplier_id, kind, origin, payment_method, channel, contact_context, amount, currency,
            original_amount, original_currency, ordered_at, received_at, recorded_at, payment_order_status,
            invoice_id, device_id, unit_id, eet_decision, corrects_event_id
        ) VALUES (
            :public_id, :supplier_id, :kind, :origin, :payment_method, :channel, :contact_context, :amount, :currency,
            :original_amount, :original_currency, :ordered_at, :received_at, :recorded_at, :payment_order_status,
            :invoice_id, :device_id, :unit_id, :eet_decision, :corrects_event_id
        )')->execute(array_replace([
            'public_id' => $uuid, 'supplier_id' => $this->company, 'kind' => 'payment', 'origin' => 'api',
            'payment_method' => null, 'channel' => 'cash', 'contact_context' => 'in_person', 'amount' => '20.00',
            'currency' => 'CZK', 'original_amount' => null, 'original_currency' => null, 'ordered_at' => null,
            'received_at' => null, 'recorded_at' => self::DAY . ' 12:00:00', 'payment_order_status' => 'settled',
            'invoice_id' => null, 'device_id' => $this->device, 'unit_id' => $this->unit,
            'eet_decision' => 'inactive', 'corrects_event_id' => null,
        ], $overrides));
        return ['id' => (int) $this->pdo->lastInsertId(), 'uuid' => $uuid];
    }

    private function record(int $company, int $event, string $status, ?string $pok = null, string $kind = 'sale'): int
    {
        $this->pdo->prepare("INSERT INTO eet_records (public_id, supplier_id, payment_event_id, kind, environment,
            eic, sale_at, sale_at_offset, total_amount, status, deadline_at, pok)
            SELECT ?, ?, id, ?, 'playground', 'CZ00000019', ?, '+02:00', amount, ?, ?, ?
            FROM payment_events WHERE id = ?")->execute([
            EetValues::uuid4(), $company, $kind, self::DAY . ' 12:00:00', $status, self::DAY . ' 12:30:00', $pok, $event,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function invoice(int $company, string $number): int
    {
        $this->pdo->prepare("INSERT INTO clients (supplier_id, company_name, street, city, zip, country_id, main_email,
            language, currency_default_id, is_customer)
            SELECT id, 'Testovací klient', 'Testovací 1', 'Praha', '11000', country_id, 'klient@example.test', 'cs', default_currency_id, 1
            FROM supplier WHERE id = ?")->execute([$company]);
        $client = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO invoices (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date,
            due_date, currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat, status, vat_classification_code)
            SELECT id, ?, 'invoice', ?, ?, ?, ?, default_currency_id, 0, 120.30, 0, 120.30, 'issued', '1'
            FROM supplier WHERE id = ?")->execute([$number, $client, self::DAY, self::DAY, self::DAY, $company]);
        return (int) $this->pdo->lastInsertId();
    }

    private function cashDocument(int $company, string $number, string $direction = 'in'): int
    {
        $registerQuery = $this->pdo->prepare('SELECT id FROM cash_registers WHERE supplier_id = ? ORDER BY id LIMIT 1');
        $registerQuery->execute([$company]);
        $register = (int) $registerQuery->fetchColumn();
        if ($register === 0) {
            $this->pdo->prepare("INSERT INTO cash_registers (supplier_id, name) VALUES (?, 'Testovací pokladna')")->execute([$company]);
            $register = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare("INSERT INTO cash_documents (supplier_id, register_id, doc_type, purpose, doc_number,
            issue_date, description, total_amount, status)
            VALUES (?, ?, ?, 'other', ?, ?, 'Testovací doklad', 20.00, 'posted')")
            ->execute([$company, $register, $direction, $number, self::DAY]);
        return (int) $this->pdo->lastInsertId();
    }

    private function allocateCashDocument(int $company, int $event, int $document, string $amount = '20.00'): void
    {
        $this->pdo->prepare('INSERT INTO payment_event_allocations (supplier_id, payment_event_id, cash_document_id, amount)
            VALUES (?, ?, ?, ?)')->execute([$company, $event, $document, $amount]);
    }

    private function totalsByCurrency(array $totals): array
    {
        $indexed = array_column($totals, 'total', 'currency');
        ksort($indexed);
        return $indexed;
    }
}
