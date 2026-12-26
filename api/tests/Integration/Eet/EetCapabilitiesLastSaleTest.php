<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Eet;

use DI\Container;
use MyInvoice\Action\Eet\EetCapabilitiesAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Eet\EetCorrectionService;
use MyInvoice\Service\Eet\EetCredentialProvider;
use MyInvoice\Service\Eet\EetDeviceRepository;
use MyInvoice\Service\Eet\EetPaymentCommand;
use MyInvoice\Service\Eet\Transport\EetTransportInterface;
use MyInvoice\Tests\Support\ScriptedEetTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Symfony\Component\Clock\MockClock;

/**
 * Poslední tržba pokladních zařízení ve schopnostech EET (`devices[].last_sequence_number`,
 * `devices[].last_sale_at`): bez tržby null, jinak nejvyšší přidělené číslo zařízení
 * a čas téže tržby, oprava se počítá, tržby jiného zařízení a externí evidence ne.
 */
#[Group('integration')]
final class EetCapabilitiesLastSaleTest extends TestCase
{
    private Container $container;
    private Connection $db;
    private MockClock $clock;
    private int $supplierId = 0;
    private int $clientId = 0;
    private int $currencyId = 0;
    private int $userId = 0;
    /** @var array<string,int> */
    private array $devices = [];
    /** @var array<string,string> */
    private array $codes = [];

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
        foreach (['front' => 'Pokladna', 'back' => 'Bar', 'idle' => 'Rezerva'] as $key => $name) {
            $this->codes[$key] = strtoupper($key[0]) . substr(bin2hex(random_bytes(6)), 0, 10);
            $pdo->prepare('INSERT INTO eet_devices (supplier_id, unit_id, code, name) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplierId, $unitId, $this->codes[$key], $name]);
            $this->devices[$key] = (int) $pdo->lastInsertId();
        }
        $pdo->prepare(
            "INSERT INTO eet_settings (supplier_id, enabled, environment, eic, active_from, regime, default_device_id)
             VALUES (?, 1, 'playground', 'CZ00000019', '2026-01-01', 'standard', ?)"
        )->execute([$this->supplierId, $this->devices['front']]);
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

    public function testCapabilitiesExposeEndOfRecordingPeriod(): void
    {
        $this->db->pdo()->prepare('UPDATE eet_settings SET active_to = ? WHERE supplier_id = ?')
            ->execute(['2026-12-31', $this->supplierId]);
        self::assertSame('2026-12-31', $this->capabilities()['active_to']);
    }

    public function testDeviceWithoutSaleHasNullLastSale(): void
    {
        $devices = $this->devices();
        foreach (['front', 'back', 'idle'] as $key) {
            self::assertNull($devices[$key]['last_sequence_number']);
            self::assertNull($devices[$key]['last_sale_at']);
        }
    }

    public function testDevicesIncludeValidityOfTheirReportingUnit(): void
    {
        $this->db->pdo()->prepare('UPDATE eet_units SET valid_to = ? WHERE supplier_id = ?')
            ->execute(['2026-12-31', $this->supplierId]);

        $device = $this->devices()['front'];
        self::assertSame(11, $device['unit_number']);
        self::assertSame('2026-01-01', $device['unit_valid_from']);
        self::assertSame('2026-12-31', $device['unit_valid_to']);
    }

    public function testLastSaleIsTheHighestNumberOfTheDeviceIncludingCorrection(): void
    {
        $command = $this->command();
        $first = $command->accept($this->supplierId, $this->userId, 'last-front-0001', $this->cash(1210, 'front'));
        $this->clock->modify('+5 minutes');
        $command->accept($this->supplierId, $this->userId, 'last-front-0002', $this->cash(500, 'front'));
        $this->clock->modify('+5 minutes');
        $command->accept($this->supplierId, $this->userId, 'last-back-0001', $this->cash(80, 'back'));

        $devices = $this->devices();
        self::assertSame(['2026/000002', '2026-11-02T10:05:00+01:00'], [$devices['front']['last_sequence_number'], $devices['front']['last_sale_at']]);
        self::assertSame(['2026/000001', '2026-11-02T10:10:00+01:00'], [$devices['back']['last_sequence_number'], $devices['back']['last_sale_at']],
            'Tržba jiného zařízení se nepromíchá.');
        self::assertNull($devices['idle']['last_sequence_number']);

        $this->clock->modify('+1 hour');
        $correction = $this->container->get(EetCorrectionService::class)->create($this->supplierId, $this->userId,
            (int) $first['eet']['record_id'], 'last-corr-0001', ['amount' => '210', 'reason' => 'refund', 'device_id' => $this->devices['front']]);
        self::assertSame('2026/000003', $correction['correction']['sequence_number']);

        $devices = $this->devices();
        self::assertSame(['2026/000003', '2026-11-02T11:10:00+01:00'], [$devices['front']['last_sequence_number'], $devices['front']['last_sale_at']],
            'Oprava je tržba se svým číslem z řady zařízení.');
        self::assertSame('2026/000001', $devices['back']['last_sequence_number']);
    }

    public function testNumberFromNewYearWinsOverHigherNumberOfPreviousYear(): void
    {
        $this->db->pdo()->prepare("UPDATE eet_devices SET sequence_year = 2026, next_sequence = 999 WHERE id = ?")
            ->execute([$this->devices['front']]);
        $this->command()->accept($this->supplierId, $this->userId, 'last-year-0001', $this->cash(100, 'front'));
        $this->clock->modify('+60 days');
        $this->command()->accept($this->supplierId, $this->userId, 'last-year-0002', $this->cash(100, 'front'));

        $front = $this->devices()['front'];
        self::assertSame(['2027/000001', '2027-01-01T10:00:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);
    }

    public function testSevenDigitSequenceWinsEvenWhenItsSaleTimeIsOlder(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE eet_devices SET sequence_year = 2026, next_sequence = 999999 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $this->devices['front']]);
        $first = $this->command()->accept($this->supplierId, $this->userId, 'last-wide-0001', $this->cash(100, 'front'));
        $this->command()->accept($this->supplierId, $this->userId, 'last-wide-0002', $this->cash(100, 'front') + [
            'received_at' => '2026-11-02T09:00:00+01:00',
        ]);

        $front = $this->devices()['front'];
        self::assertSame(['2026/1000000', '2026-11-02T09:00:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);

        $this->clock->modify('+5 minutes');
        $this->container->get(EetCorrectionService::class)->create($this->supplierId, $this->userId,
            (int) $first['eet']['record_id'], 'last-wide-correction', ['amount' => '10', 'reason' => 'refund']);
        $front = $this->devices()['front'];
        self::assertSame(['2026/1000001', '2026-11-02T10:05:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);

        $pdo->prepare('UPDATE eet_devices SET next_sequence = 1000005 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $this->devices['front']]);
        $front = $this->devices()['front'];
        self::assertSame(['2026/1000001', '2026-11-02T10:05:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);
    }

    public function testExternalRecordingIsNotCountedEvenWithTheSameDeviceCode(): void
    {
        $this->command()->accept($this->supplierId, $this->userId, 'last-front-0001', $this->cash(100, 'front'));
        $external = $this->command()->accept($this->supplierId, $this->userId, 'last-ext-0001', [
            'eet_context' => 'external', 'amount' => '99.90', 'channel' => 'card_online', 'contact_context' => 'remote',
            'external_eet' => ['id_pokl' => $this->codes['front'], 'porad_cis' => '2026/999999'],
        ]);
        self::assertSame('external', $external['eet']['status']);

        $front = $this->devices()['front'];
        self::assertSame('2026/000001', $front['last_sequence_number'], 'Číslo z jiného systému není z řady zařízení.');
    }

    public function testRepositoryRequiresBothTheDeviceAndRecordToBelongToTheSupplier(): void
    {
        $device = $this->devices['front'];
        $sale = $this->command()->accept($this->supplierId, $this->userId, 'last-tenant-sale', $this->cash(100, 'front'));
        $pdo = $this->db->pdo();
        $other = $pdo->prepare('SELECT id FROM supplier WHERE id <> ? ORDER BY id LIMIT 1');
        $other->execute([$this->supplierId]);
        $otherSupplier = (int) $other->fetchColumn();
        self::assertGreaterThan(0, $otherSupplier);

        $repository = $this->container->get(EetDeviceRepository::class);
        self::assertSame([], $repository->lastSales($otherSupplier, [$device]));

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE eet_records SET supplier_id = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$otherSupplier, $this->supplierId, (int) $sale['eet']['record_id']]);
            self::assertSame([], $repository->lastSales($this->supplierId, [$device]));
            self::assertSame([], $repository->lastSales($otherSupplier, [$device]));
        } finally {
            $pdo->rollBack();
        }
    }

    public function testDiagnosticCountsOnlyIfItTookASequenceNumber(): void
    {
        $this->command()->accept($this->supplierId, $this->userId, 'last-diag-0001', $this->cash(100, 'front'));
        $this->clock->modify('+5 minutes');
        $next = $this->command()->accept($this->supplierId, $this->userId, 'last-diag-0002', $this->cash(100, 'front'));
        $setDiagnostic = $this->db->pdo()->prepare("UPDATE eet_records SET kind = 'diagnostic', sequence_number = ? WHERE supplier_id = ? AND id = ?");
        $setDiagnostic->execute([null, $this->supplierId, (int) $next['eet']['record_id']]);
        $front = $this->devices()['front'];
        self::assertSame(['2026/000001', '2026-11-02T10:00:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);

        $setDiagnostic->execute(['2026/000002', $this->supplierId, (int) $next['eet']['record_id']]);
        $front = $this->devices()['front'];
        self::assertSame(['2026/000002', '2026-11-02T10:05:00+01:00'], [$front['last_sequence_number'], $front['last_sale_at']]);
    }

    // ── pomocníci ───────────────────────────────────────────────────────────

    private function capabilities(): array
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/eet/capabilities')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin']);
        $response = $this->container->get(EetCapabilitiesAction::class)($request, new Psr7Response());
        self::assertSame(200, $response->getStatusCode());
        $response->getBody()->rewind();
        return (array) json_decode((string) $response->getBody(), true);
    }

    /** @return array<string, array<string,mixed>> zařízení ze schopností podle klíče */
    private function devices(): array
    {
        $body = $this->capabilities();
        $byId = array_column($body['devices'], null, 'id');
        $out = [];
        foreach ($this->devices as $key => $id) {
            self::assertArrayHasKey($id, $byId);
            $out[$key] = $byId[$id];
        }
        return $out;
    }

    private function command(): EetPaymentCommand
    {
        return $this->container->get(EetPaymentCommand::class);
    }

    /** @return array<string,mixed> */
    private function cash(float $amount, string $device): array
    {
        return [
            'invoice_id' => $this->invoice($amount),
            'amount' => number_format($amount, 2, '.', ''),
            'channel' => 'cash',
            'contact_context' => 'in_person',
            'device_id' => $this->devices[$device],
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
}
