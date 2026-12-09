<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Payment;

use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Payment\PaymentOrderService;
use PHPUnit\Framework\TestCase;

final class PaymentOrderServiceAccountMatchTest extends TestCase
{
    private \ReflectionClass $ref;
    private PaymentOrderService $service;

    protected function setUp(): void
    {
        $this->ref = new \ReflectionClass(PaymentOrderService::class);
        $this->service = $this->ref->newInstanceWithoutConstructor();
    }

    public function testForeignIbanDifferentFromPublishedIbanIsNotListed(): void
    {
        $accounts = $this->registry('<nestandardniUcet cislo="DE64 1007 0000 0123 4567 00"/>');

        self::assertFalse($this->accountMatches(['iban' => 'DE09100700000987654300'], $accounts));
    }

    public function testForeignIbanPublishedInRegistryMatchesIgnoringSpaces(): void
    {
        $accounts = $this->registry('<nestandardniUcet cislo="DE64 1007 0000 0123 4567 00"/>');

        self::assertTrue($this->accountMatches(['iban' => 'de64 1007 0000 0123 4567 00'], $accounts));
    }

    public function testCzechAccountStillComparedByNumberAndBank(): void
    {
        $accounts = $this->registry('<standardniUcet predcisli="19" cislo="2000145399" kodBanky="0800"/>');

        self::assertTrue($this->accountMatches(['account_number' => '19-2000145399', 'bank_code' => '0800'], $accounts));
        self::assertFalse($this->accountMatches(['account_number' => '19-2000145399', 'bank_code' => '0100'], $accounts));
    }

    /** @return list<array<string,mixed>> */
    private function registry(string $account): array
    {
        $xml = <<<XML
            <soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">
              <soapenv:Body>
                <StatusNespolehlivyPlatceRozsirenyResponse xmlns="http://adis.mfcr.cz/rozhraniCRPDPH/">
                  <status statusCode="0" statusText="OK"/>
                  <statusPlatceDPH dic="12345678" nespolehlivyPlatce="NE" cisloFu="451">
                    <zverejneneUcty><ucet>{$account}</ucet></zverejneneUcty>
                  </statusPlatceDPH>
                </StatusNespolehlivyPlatceRozsirenyResponse>
              </soapenv:Body>
            </soapenv:Envelope>
            XML;
        $parsed = CrpDphClient::parseResponse($xml, '12345678');
        self::assertTrue($parsed['found']);
        self::assertCount(1, $parsed['accounts']);

        return $parsed['accounts'];
    }

    /**
     * @param array<string,?string> $payee
     * @param list<array<string,mixed>> $accounts
     */
    private function accountMatches(array $payee, array $accounts): bool
    {
        return (bool) $this->ref->getMethod('accountMatches')->invoke($this->service, $payee, $accounts);
    }
}
