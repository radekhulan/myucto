<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Import;

use MyInvoice\Service\Import\VendorVatIdSelection;
use PHPUnit\Framework\TestCase;

/**
 * Zahraniční firma registrovaná k DPH v ČR uvádí na faktuře DIČ svého státu i české DIČ.
 * Model vybíral nekonzistentně, které dá do `dic`; u tuzemského plnění musí na kartu
 * i do snapshotu dokladu jít české DIČ, jinak KH B.2 nese cizí DIČ. Data jsou syntetická.
 */
final class VendorVatIdSelectionTest extends TestCase
{
    private const DE = 'DE999999999';
    private const CZ = 'CZ68400001';

    /** @return array<string,mixed> */
    private static function payload(string $dic, array $vatIds, array $overrides = []): array
    {
        return array_replace([
            'vendor' => [
                'company_name' => 'Musterfirma GmbH',
                'ic'           => null,
                'dic'          => $dic,
                'vat_dic'      => null,
                'vat_ids'      => $vatIds,
                'country_iso2' => 'DE',
            ],
            'customer' => ['company_name' => 'Testovací odběratel s.r.o.', 'dic' => 'CZ12345679'],
            'reverse_charge' => false,
            'items' => [['description' => 'Služba', 'vat_rate' => 21]],
            'vat_recap' => [['rate' => 21, 'base' => 1000, 'vat' => 210]],
        ], $overrides);
    }

    public function testDomesticSupplyPrefersCzechDicWhenModelReturnedForeignOne(): void
    {
        $vendor = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE, self::CZ]));

        self::assertSame(self::CZ, $vendor['dic']);
        self::assertSame([self::DE, self::CZ], $vendor['vat_ids']);
    }

    public function testResultDoesNotDependOnWhichDicModelPutFirst(): void
    {
        $a = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE, self::CZ]));
        $b = VendorVatIdSelection::vendor(self::payload(self::CZ, [self::CZ, self::DE]));
        $c = VendorVatIdSelection::vendor(self::payload('DE 999 999 999, CZ 684 00 001', []));

        self::assertSame(self::CZ, $a['dic']);
        self::assertSame(self::CZ, $b['dic']);
        self::assertSame(self::CZ, $c['dic']);
        self::assertSame([self::DE, self::CZ], $c['vat_ids']);
    }

    public function testReverseChargeKeepsForeignDic(): void
    {
        $vendor = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE, self::CZ], [
            'reverse_charge' => true,
            'items' => [['description' => 'Služba', 'vat_rate' => 0]],
            'vat_recap' => [],
        ]));

        self::assertSame(self::DE, $vendor['dic']);
    }

    public function testForeignVatRateKeepsForeignDic(): void
    {
        $vendor = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE, self::CZ], [
            'items' => [['description' => 'Leistung', 'vat_rate' => 19]],
            'vat_recap' => [['rate' => 19, 'base' => 1000, 'vat' => 190]],
        ]));

        self::assertSame(self::DE, $vendor['dic']);
    }

    public function testCustomerWithForeignDicIsNotDomesticSupply(): void
    {
        self::assertFalse(VendorVatIdSelection::isDomesticSupply(self::payload(self::DE, [], [
            'customer' => ['dic' => 'SK2020202020'],
        ])));
    }

    public function testSingleForeignDicStaysUnchanged(): void
    {
        $vendor = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE]));

        self::assertSame(self::DE, $vendor['dic']);
        self::assertSame([self::DE], $vendor['vat_ids']);
    }

    public function testGroupRegistrationIsNotChosenAsSubjectDic(): void
    {
        $vendor = VendorVatIdSelection::vendor(self::payload(self::DE, [self::DE, 'CZ699000123', self::CZ]));

        self::assertSame(self::CZ, $vendor['dic']);
        self::assertSame('CZ699000123', $vendor['vat_dic']);
    }
}
