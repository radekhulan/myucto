<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Eet;

use DI\Container;
use MyInvoice\Action\Eet\EetRecordAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Eet\EetCorrectionService;
use MyInvoice\Service\Eet\EetCredentialProvider;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\EetQueueService;
use MyInvoice\Service\Eet\EetRecordingPolicy;
use MyInvoice\Service\Eet\EetSalesSummaryService;
use MyInvoice\Service\Eet\EetSettingsService;
use MyInvoice\Service\Eet\Transport\EetTransportInterface;
use MyInvoice\Tests\Support\ScriptedEetTransport;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Symfony\Component\Clock\MockClock;

/**
 * Způsob platby v evidenci tržeb: `channel` a `payment_method` u záznamů seznamu
 * a detailu a rozpad potvrzených tržeb podle kanálu v souhrnu (`by_channel`).
 * Tržby hotově, kartou a QR, oprava hotovostní tržby a jedna čekající tržba.
 */
#[Group('integration')]
final class EetPaymentChannelTest extends TestCase
{
    private Container $container;
    private Connection $db;
    private MockClock $clock;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $userId = 0;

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

        $country = (int) $pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn();
        $this->currencyId = (int) $pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn();
        $vat = (int) $pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, min($country, $this->currencyId, $vat, $this->userId));

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['Synthetic EET s.r.o.', 'Test 1', 'Praha', '11000', $country, uniqid('eet-') . '@example.com', $this->currencyId, $vat]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO clients
                (supplier_id, company_name, street, city, zip, country_id, main_email, language, currency_default_id, is_customer)
             VALUES (?, "Odběratel s.r.o.", "Test 1", "Praha", "11000", ?, "test@example.com", "cs", ?, 1)'
        )->execute([$this->supplierId, $country, $this->currencyId]);
        $this->clientId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO eet_units (supplier_id, unit_number, name, kind, valid_from) VALUES (?, 11, 'Provozovna', 'premises', '2026-01-01')")
            ->execute([$this->supplierId]);
        $unitId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO eet_devices (supplier_id, unit_id, code, name) VALUES (?, ?, ?, 'Web')")
            ->execute([$this->supplierId, $unitId, 'T' . substr(bin2hex(random_bytes(6)), 0, 10)]);
        $deviceId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO eet_settings (supplier_id, enabled, environment, eic, active_from, regime, default_device_id)
             VALUES (?, 1, 'playground', 'CZ00000019', '2026-01-01', 'standard', ?)"
        )->execute([$this->supplierId, $deviceId]);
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
        if ($this->supplierId !== 0) {
            foreach ([
                'DELETE FROM eet_attempts WHERE supplier_id = ?',
                'DELETE FROM eet_records WHERE supplier_id = ?',
                'DELETE FROM payment_event_allocations WHERE supplier_id = ?',
                'DELETE FROM payment_events WHERE supplier_id = ?',
                'DELETE FROM eet_settings WHERE supplier_id = ?',
                'DELETE FROM eet_devices WHERE supplier_id = ?',
                'DELETE FROM eet_units WHERE supplier_id = ?',
                'DELETE FROM activity_log WHERE supplier_id = ?',
                'UPDATE invoice_payments SET tax_document_invoice_id = NULL WHERE supplier_id = ?',
                'DELETE FROM invoice_payments WHERE supplier_id = ?',
                'DELETE FROM invoices WHERE supplier_id = ?',
                'DELETE FROM clients WHERE supplier_id = ?',
                'DELETE FROM supplier WHERE id = ?',
            ] as $sql) {
                $pdo->prepare($sql)->execute([$this->supplierId]);
            }
        }
        $this->db->close();
    }

    public function testRecordListAndDetailCarryPaymentChannelOfTheEvent(): void
    {
        $ids = $this->seedSales();
        $records = $this->container->get(EetRecordAction::class);

        $list = $this->json($records->list($this->request(['limit' => '50']), new Psr7Response()));
        $byId = [];
        foreach ($list['items'] as $item) {
            $byId[$item['record_id']] = [$item['kind'], $item['channel'], $item['payment_method']];
        }
        $expected = [
            $ids['cash'] => ['sale', 'cash', 'cash'],
            $ids['card'] => ['sale', 'card_terminal', 'card'],
            $ids['qr'] => ['sale', 'qr_in_person', 'bank_transfer'],
            $ids['correction'] => ['correction', 'cash', 'cash'],
            $ids['waiting'] => ['sale', 'cash', 'cash'],
        ];
        ksort($expected);
        ksort($byId);
        self::assertSame($expected, $byId, 'Oprava nese způsob platby opravované tržby.');

        $corrections = $this->json($records->list($this->request(['kind' => 'correction']), new Psr7Response()));
        self::assertSame([[$ids['correction'], 'cash']], array_map(
            static fn (array $i): array => [$i['record_id'], $i['channel']], $corrections['items']));

        $detail = $this->json($records->detail($this->request(), new Psr7Response(), ['id' => (string) $ids['cash']]));
        self::assertSame(['cash', 'cash'], [$detail['channel'], $detail['payment_method']]);
        self::assertSame([['correction', 'cash', 'cash']], array_map(
            static fn (array $c): array => [$c['kind'], $c['channel'], $c['payment_method']], $detail['corrections']));

        $preview = $this->container->get(EetCorrectionService::class)->preview($this->supplierId, $ids['card'], ['amount' => '100', 'reason' => 'refund']);
        self::assertSame('card_terminal', $preview['original']['channel']);
    }

    public function testRecordWithoutPaymentEventHasNullChannel(): void
    {
        $ids = $this->seedSales();
        // Záznam bez platební události (payment_event_id je nullable): způsob platby nelze určit.
        $this->db->pdo()->prepare('UPDATE eet_records SET payment_event_id = NULL WHERE id = ? AND supplier_id = ?')
            ->execute([$ids['qr'], $this->supplierId]);

        $records = $this->container->get(EetRecordAction::class);
        $item = array_values(array_filter(
            $this->json($records->list($this->request(), new Psr7Response()))['items'],
            static fn (array $i): bool => $i['record_id'] === $ids['qr'],
        ))[0];
        self::assertNull($item['channel']);
        self::assertNull($item['payment_method']);

        $today = $this->summary()['today'];
        self::assertSame([
            ['channel' => 'cash', 'count' => 2, 'total' => '1000.00'],
            ['channel' => 'card_terminal', 'count' => 1, 'total' => '500.00'],
            ['channel' => null, 'count' => 1, 'total' => '300.00'],
        ], $today['by_channel']);
    }

    public function testSummaryBreakdownByChannelAddsUpToConfirmedTotal(): void
    {
        $this->seedSales();
        // Tržba z jiného dne do denního rozpadu nepatří, do měsíčního ano.
        $this->clock->modify('+1 day');
        $this->command()->accept($this->supplierId, $this->userId, 'chan-next-day', $this->payment(40, 'card_terminal'));

        $summary = $this->summary();
        $today = $summary['today'];
        self::assertSame('1800.00', $today['confirmed_total']);
        self::assertSame(4, $today['confirmed_count']);
        self::assertSame(1, $today['waiting']);
        self::assertSame([
            ['channel' => 'cash', 'count' => 2, 'total' => '1000.00'],
            ['channel' => 'card_terminal', 'count' => 1, 'total' => '500.00'],
            ['channel' => 'qr_in_person', 'count' => 1, 'total' => '300.00'],
        ], $today['by_channel'], 'Oprava se odečte od hotovosti, čekající tržba se nepočítá.');
        self::assertSame($today['confirmed_total'], self::sum($today['by_channel']));
        self::assertSame($today['confirmed_count'], array_sum(array_column($today['by_channel'], 'count')));

        $month = $summary['month'];
        self::assertSame('1840.00', $month['confirmed_total']);
        self::assertSame(['count' => 2, 'total' => '540.00'], array_intersect_key($month['by_channel'][1], ['count' => 0, 'total' => 0]));
        self::assertSame($month['confirmed_total'], self::sum($month['by_channel']));

        $empty = $this->container->get(EetRecordAction::class)->summary($this->request(['date' => '2026-10-15']), new Psr7Response());
        self::assertSame([], $this->json($empty)['month']['by_channel']);
    }

    public function testSummaryRemainsConsistentWhenAnotherConnectionConfirmsAfterThePeriodSelect(): void
    {
        $ids = $this->seedSales();
        $writer = $this->db->pdo();
        $reader = Connection::withoutSharedTestConnection(
            static fn (): Connection => new Connection(Config::load(dirname(__DIR__, 4))),
        );
        $updated = false;
        $reader->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [EetSummaryObservedStatement::class, [
            function (string $sql) use ($writer, $ids, &$updated): void {
                if ($updated || !str_contains($sql, 'AS confirmed_total') || !str_contains($sql, 'FROM eet_records')) {
                    return;
                }
                $confirm = $writer->prepare("UPDATE eet_records SET status = 'confirmed' WHERE supplier_id = ? AND id = ? AND status = 'pending'");
                $confirm->execute([$this->supplierId, $ids['waiting']]);
                $updated = $confirm->rowCount() === 1;
            },
        ]]);
        try {
            $summary = (new EetSalesSummaryService(
                $reader,
                $this->container->get(EetSettingsService::class),
                $this->container->get(EetRecordingPolicy::class),
                $this->container->get(EetQueueService::class),
                $this->clock,
            ))->summary($this->supplierId, '2026-11-02');

            self::assertTrue($updated);
            self::assertSame('1800.00', $summary['today']['confirmed_total']);
            self::assertSame($summary['today']['confirmed_total'], self::sum($summary['today']['by_channel']));
            self::assertSame($summary['today']['confirmed_count'], array_sum(array_column($summary['today']['by_channel'], 'count')));
            self::assertSame('1900.00', $summary['month']['confirmed_total']);
            self::assertSame($summary['month']['confirmed_total'], self::sum($summary['month']['by_channel']));
        } finally {
            $reader->close();
        }
    }

    public function testCorrectionAppearsAsNegativeCashOnItsOwnDay(): void
    {
        $ids = $this->seedSales();
        $this->db->pdo()->prepare('UPDATE eet_records SET sale_at = ? WHERE supplier_id = ? AND id = ?')
            ->execute(['2026-11-03 11:00:00', $this->supplierId, $ids['correction']]);

        $response = $this->container->get(EetRecordAction::class)->summary($this->request(['date' => '2026-11-03']), new Psr7Response());
        self::assertSame(200, $response->getStatusCode());
        $summary = $this->json($response);
        self::assertSame('-210.00', $summary['today']['confirmed_total']);
        self::assertSame([['channel' => 'cash', 'count' => 1, 'total' => '-210.00']], $summary['today']['by_channel']);
        self::assertSame('1800.00', $summary['month']['confirmed_total']);
    }

    public function testChannelAggregateKeepsCentsAboveTheAmountLimitOfASingleRecord(): void
    {
        $ids = $this->seedSales();
        $pdo = $this->db->pdo();
        $update = $pdo->prepare("UPDATE eet_records SET total_amount = ?, status = 'confirmed' WHERE supplier_id = ? AND id = ?");
        $update->execute(['99999999.91', $this->supplierId, $ids['cash']]);
        $update->execute(['99999999.99', $this->supplierId, $ids['waiting']]);

        $today = $this->summary()['today'];
        self::assertSame('200000589.90', $today['confirmed_total']);
        self::assertSame(['channel' => 'cash', 'count' => 3, 'total' => '199999789.90'], $today['by_channel'][0]);
        self::assertSame($today['confirmed_total'], self::sum($today['by_channel']));
    }

    // ── pomocníci ───────────────────────────────────────────────────────────

    /**
     * 10:00 hotově 1210, 10:01 kartou 500, 10:02 QR 300 (záměr a potvrzení),
     * 11:00 oprava hotovostní tržby −210, 11:05 hotově 100 se zablokovaným odesíláním (čeká).
     *
     * @return array{cash:int, card:int, qr:int, correction:int, waiting:int}
     */
    private function seedSales(): array
    {
        $command = $this->command();
        $cash = $command->accept($this->supplierId, $this->userId, 'chan-cash-0001', $this->payment(1210, 'cash'));
        $this->clock->modify('+1 minute');
        $card = $command->accept($this->supplierId, $this->userId, 'chan-card-0001', $this->payment(500, 'card_terminal'));
        $this->clock->modify('+1 minute');
        $intent = $command->createIntent($this->supplierId, $this->userId, null, ['invoice_id' => $this->invoice(300)]);
        $qr = $command->confirmIntent($this->supplierId, $this->userId, $intent['payment_event_id'], 'chan-qr-0001', []);
        $this->clock->modify('+58 minutes');
        $correction = $this->container->get(EetCorrectionService::class)
            ->create($this->supplierId, $this->userId, (int) $cash['eet']['record_id'], 'chan-corr-0001', ['amount' => '210', 'reason' => 'refund']);
        $this->clock->modify('+5 minutes');
        $this->db->pdo()->prepare('UPDATE eet_settings SET dispatch_blocked = 1 WHERE supplier_id = ?')->execute([$this->supplierId]);
        $waiting = $command->accept($this->supplierId, $this->userId, 'chan-wait-0001', $this->payment(100, 'cash'));
        $this->db->pdo()->prepare('UPDATE eet_settings SET dispatch_blocked = 0 WHERE supplier_id = ?')->execute([$this->supplierId]);

        self::assertSame(['confirmed', 'confirmed', 'confirmed', 'confirmed', 'pending'], [
            $cash['eet']['status'], $card['eet']['status'], $qr['eet']['status'], $correction['correction']['status'], $waiting['eet']['status'],
        ]);
        return [
            'cash' => (int) $cash['eet']['record_id'],
            'card' => (int) $card['eet']['record_id'],
            'qr' => (int) $qr['eet']['record_id'],
            'correction' => (int) $correction['correction']['record_id'],
            'waiting' => (int) $waiting['eet']['record_id'],
        ];
    }

    /** @return array<string,mixed> */
    private function summary(): array
    {
        $response = $this->container->get(EetRecordAction::class)->summary($this->request(['date' => '2026-11-02']), new Psr7Response());
        self::assertSame(200, $response->getStatusCode());
        return $this->json($response);
    }

    /** @param list<array{total:string}> $items */
    private static function sum(array $items): string
    {
        return array_reduce($items, static fn (string $sum, array $item): string => bcadd($sum, $item['total'], 2), '0.00');
    }

    private function command(): EetPaymentCommand
    {
        return $this->container->get(EetPaymentCommand::class);
    }

    /** @return array<string,mixed> */
    private function payment(float $amount, string $channel): array
    {
        return [
            'invoice_id' => $this->invoice($amount),
            'amount' => number_format($amount, 2, '.', ''),
            'channel' => $channel,
            'contact_context' => 'in_person',
        ];
    }

    private function invoice(float $total): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO invoices
                (supplier_id, varsymbol, invoice_type, client_id, issue_date, tax_date, due_date,
                 currency_id, reverse_charge, total_without_vat, total_vat, total_with_vat, advance_paid_amount,
                 bank_snapshot, status, vat_classification_code, created_by)
             VALUES (?, ?, "invoice", ?, "2026-11-01", "2026-11-01", "2026-11-15", ?, 0, ?, 0, ?, 0, ?, "issued", "1", ?)'
        )->execute([
            $this->supplierId, (string) random_int(1000000, 9999999), $this->clientId, $this->currencyId,
            $total, $total, json_encode(['account_number' => '1000000005', 'bank_code' => '0100']), $this->userId,
        ]);
        $invoiceId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO invoice_items (invoice_id, description, quantity, unit_price_without_vat, vat_rate_id, vat_rate_snapshot,
                                        total_without_vat, total_vat, total_with_vat)
             SELECT ?, "Synthetic item", 1, ?, id, 0, ?, 0, ? FROM vat_rates ORDER BY id LIMIT 1'
        )->execute([$invoiceId, $total, $total, $total]);
        return $invoiceId;
    }

    /** @param array<string,string> $query */
    private function request(array $query = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/api/eet')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withQueryParams($query);
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        $response->getBody()->rewind();
        return (array) json_decode((string) $response->getBody(), true);
    }
}

final class EetSummaryObservedStatement extends PDOStatement
{
    protected function __construct(private readonly \Closure $afterExecute) {}

    public function execute(?array $params = null): bool
    {
        $executed = parent::execute($params);
        if ($executed) {
            ($this->afterExecute)($this->queryString);
        }
        return $executed;
    }
}
