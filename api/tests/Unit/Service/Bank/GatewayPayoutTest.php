<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank;

use MyInvoice\Service\Bank\Match\GatewayPayout;
use MyInvoice\Service\Bank\Match\PaymentGatewayCounterparty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayPayoutTest extends TestCase
{
    public function testReadsGrossAndSaleDateFromDescription(): void
    {
        $payout = GatewayPayout::detect('Synteticka banka', 'Příchozí úhrada | XX/0001 /11/26 24-11-26 T7300,00 -P92,72 -', 7207.28);

        self::assertNotNull($payout);
        self::assertSame(7300.0, $payout->gross);
        self::assertSame('2026-11-24', $payout->saleDate);
    }

    public function testGrossThatDoesNotAddUpIsIgnored(): void
    {
        self::assertNull(GatewayPayout::detect('Synteticka banka', '24-11-26 T7300,00 -P92,72', 5000.0));
    }

    #[DataProvider('counterparties')]
    public function testRecognisesPayouts(?string $name, ?string $description, bool $expected): void
    {
        self::assertSame($expected, GatewayPayout::detect($name, $description, 100.0) !== null);
        self::assertSame($expected, PaymentGatewayCounterparty::isGateway($name, $description));
    }

    /** @return iterable<string,array{?string,?string,bool}> */
    public static function counterparties(): iterable
    {
        yield 'zpracovatel karet' => ['WORLDLINE S.A.', null, true];
        yield 'dopravce s dobírkami' => ['PPL CZ s.r.o.', null, true];
        yield 'reference slepená s číslem obchodníka' => ['Banka', 'Příchozí úhrada 5000001TEYA991130', true];
        yield 'převod od klienta banky' => ['Komerční banka', 'Příchozí úhrada', false];
        yield 'část jiného slova' => ['Applikace s.r.o.', null, false];
    }

    public function testOutgoingPaymentIsNotPayout(): void
    {
        self::assertNull(GatewayPayout::detect('WORLDLINE S.A.', null, -100.0));
    }
}
