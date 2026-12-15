<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Mobile\PosGastroAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Mobile\GastroOrders;
use MyInvoice\Service\Mobile\GastroReservations;
use MyInvoice\Service\Mobile\QuickReceiptException;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class GastroReservationsTest extends StockTestCase
{
    private const FIRST = '0f53a0c9-c6d3-4912-8dcd-4d7741125bf4';
    private const SECOND = 'cbba2881-70ee-4c54-9820-bae3c83bec97';

    public function testOverlapCancellationAndReplayAreScopedToOneTableWithNoSaleSideEffects(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $other = $this->createSupplier(stockEnabled: false);
        $first = $this->table($company, 'První');
        $second = $this->table($company, 'Druhý');
        $service = $this->container->get(GastroReservations::class);
        $input = $this->draft($first);
        $reservation = $service->book($company, 101, $input);
        self::assertSame($reservation, $service->book($company, 202, $input));
        self::assertSame('booked', $reservation['status']);
        self::assertSame('2026-12-15T12:15:00+01:00', $reservation['starts_at']);
        self::assertSame('2026-12-15T13:45:00+01:00', $reservation['ends_at']);
        self::assertSame(4, $reservation['guests']);
        self::assertSame('Testovací host', $reservation['guest_name']);
        self::assertSame([], $service->day($other, '2026-12-15')['reservations']);

        $this->assertError(404, 'gastro_table_missing', fn () => $service->book($other, 202, $input));
        $this->assertError(404, 'gastro_reservation_missing', fn () => $service->transition($other, 202, $reservation['id'], 'cancelled'));
        $this->assertError(409, 'gastro_reservation_request_conflict', fn () => $service->book($company, 101, ['guests' => 6] + $input));
        $this->assertError(409, 'gastro_reservation_overlap', fn () => $service->book($company, 202, [
            'starts_at' => '2026-12-15T13:30', 'request_key' => self::SECOND,
        ] + $input));

        self::assertSame($second, $service->book($company, 202, $this->draft($second))['table_id']);
        $boundary = $service->book($company, 202, [
            'starts_at' => '2026-12-15T13:45', 'request_key' => self::SECOND,
        ] + $input);
        self::assertSame('booked', $boundary['status']);
        self::assertSame([$reservation['id'], $boundary['id']], array_column($service->day($company, '2026-12-15', 1, $first)['reservations'], 'id'));

        $this->assertError(409, 'gastro_reservation_status_conflict',
            fn () => $service->transition($company, 202, $reservation['id'], 'completed'));
        self::assertSame('arrived', $service->transition($company, 202, $reservation['id'], 'arrived')['status']);
        $cancelled = $service->transition($company, 202, $reservation['id'], 'cancelled');
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame($cancelled, $service->transition($company, 203, $reservation['id'], 'cancelled'));
        $replacement = $service->book($company, 203, [
            'request_key' => 'b54af46a-d109-412f-bc48-3be5b330c426',
        ] + $input);
        self::assertSame('arrived', $service->transition($company, 202, $replacement['id'], 'arrived')['status']);
        self::assertSame('completed', $service->transition($company, 202, $replacement['id'], 'completed')['status']);

        foreach (['pos_gastro_orders', 'cash_documents', 'invoices'] as $table) {
            $count = $this->db->pdo()->prepare("SELECT COUNT(*) FROM $table WHERE supplier_id = ?");
            $count->execute([$company]);
            self::assertSame(0, (int) $count->fetchColumn(), $table);
        }
    }

    public function testDayIncludesPreviousEveningOverlapAndRejectsImpossibleOrAmbiguousPragueTimes(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $table = $this->table($company, 'Na terase');
        $service = $this->container->get(GastroReservations::class);
        $reservation = $service->book($company, 101, [
            'starts_at' => '2026-12-15T23:30', 'duration_minutes' => 120,
        ] + $this->draft($table));
        self::assertSame('2026-12-16T01:30:00+01:00', $reservation['ends_at']);
        self::assertSame([$reservation], $service->day($company, '2026-12-16')['reservations']);
        self::assertSame([], $service->day($company, '2026-12-17')['reservations']);
        foreach (['2026-03-29T02:30', '2026-10-25T02:30', '2026-01-32T12:00', '2026-12-15T99:15'] as $time) {
            $this->assertError(422, 'validation_failed', fn () => $service->book($company, 101, ['starts_at' => $time] + $this->draft($table)));
        }
        $this->assertError(422, 'validation_failed', fn () => $service->day($company, '2026-02-29'));
    }

    public function testTwoDatabaseConnectionsSerializeReservationWritesOnTableRow(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $table = $this->table($company, 'U okna');
        $secondConnection = Connection::withoutSharedTestConnection(
            fn (): Connection => new Connection($this->container->get(Config::class)),
        );
        $firstPdo = $this->db->pdo();
        $secondPdo = $secondConnection->pdo();
        $secondPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $second = new GastroReservations($secondConnection);
        $firstPdo->beginTransaction();
        try {
            $lock = $firstPdo->prepare('SELECT id FROM pos_gastro_tables WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$company, $table]);
            self::assertSame($table, (int) $lock->fetchColumn());
            try {
                $second->book($company, 202, $this->draft($table));
                self::fail('Souběžná rezervace obešla zámek stolu.');
            } catch (PDOException $error) {
                self::assertSame(1205, (int) ($error->errorInfo[1] ?? 0));
                self::assertFalse($secondPdo->inTransaction());
            }
        } finally {
            $firstPdo->rollBack();
        }
        try {
            self::assertSame('booked', $second->book($company, 202, $this->draft($table))['status']);
            $first = $this->container->get(GastroReservations::class);
            $this->assertError(409, 'gastro_reservation_overlap', fn () => $first->book($company, 101, [
                'request_key' => self::SECOND,
            ] + $this->draft($table)));
        } finally {
            $secondConnection->close();
        }
    }

    public function testReservationReadAndWriteRequiresGastroSessionAndHidesOtherCompanyContact(): void
    {
        $company = $this->createSupplier(stockEnabled: false);
        $other = $this->createSupplier(stockEnabled: false);
        $table = $this->table($company, 'Hlavní stůl');
        $action = $this->container->get(PosGastroAction::class);
        $request = new ServerRequestFactory()->createServerRequest('GET', '/api/pos/gastro/reservations')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => 101])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company)
            ->withAttribute('auth.effective_role', new EffectiveRole(1, 'Číšník', 'staff', true, ['pos.gastro' => 2]))
            ->withQueryParams(['day' => '2026-12-15']);
        self::assertSame(201, $action->bookReservation($request->withMethod('POST')->withParsedBody($this->draft($table)), new Response())->getStatusCode());

        $visible = $action->reservations($request, new Response());
        self::assertSame(200, $visible->getStatusCode());
        self::assertStringContainsString('Testovací host', (string) $visible->getBody());
        $hidden = $action->reservations($request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $other), new Response());
        self::assertSame([], json_decode((string) $hidden->getBody(), true, flags: JSON_THROW_ON_ERROR)['reservations']);
        $viewOnly = $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Číšník', 'staff', true, ['pos.gastro' => 1]));
        self::assertSame(200, $action->reservations($viewOnly, new Response())->getStatusCode());
        self::assertSame(403, $action->bookReservation($viewOnly->withMethod('POST')->withParsedBody($this->draft($table)), new Response())->getStatusCode());
        foreach ([
            $request->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer'),
            $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Kuchyně', 'staff', true, ['pos.kitchen' => 2])),
            $request->withAttribute('auth.effective_role', new EffectiveRole(1, 'Klient', 'client', true, ['pos.gastro' => 2])),
        ] as $denied) {
            $response = $action->reservations($denied, new Response());
            self::assertSame(403, $response->getStatusCode());
            self::assertStringNotContainsString('Testovací host', (string) $response->getBody());
        }
    }

    private function table(int $company, string $label): int
    {
        return $this->container->get(GastroOrders::class)->createTable($company, ['zone' => 'Salonek', 'label' => $label])['id'];
    }

    private function draft(int $table): array
    {
        return ['table_id' => $table, 'starts_at' => '2026-12-15T12:15', 'duration_minutes' => 90,
            'guests' => 4, 'guest_name' => 'Testovací host', 'guest_phone' => '+420 000 000 000', 'request_key' => self::FIRST];
    }

    private function assertError(int $status, string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Operace měla být odmítnuta.');
        } catch (QuickReceiptException $error) {
            self::assertSame($status, $error->httpStatus);
            self::assertSame($code, $error->errorCode);
        }
    }
}
