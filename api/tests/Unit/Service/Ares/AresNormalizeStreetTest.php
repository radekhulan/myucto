<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Ares;

use MyInvoice\Service\Ares\AresClient;
use PHPUnit\Framework\TestCase;

/**
 * Ulice z ARES (issue #252): místní část obce bez ulic nemá `nazevUlice`, adresa se
 * píše názvem části obce a číslem domu. Dřív zůstala ulice prázdná nebo jen číslo.
 */
final class AresNormalizeStreetTest extends TestCase
{
    /** @param array<string,mixed> $sidlo @return array<string,mixed> */
    private function normalize(array $sidlo): array
    {
        $m = new \ReflectionMethod(AresClient::class, 'normalize');
        $obj = (new \ReflectionClass(AresClient::class))->newInstanceWithoutConstructor();
        return $m->invoke($obj, ['ico' => '08701083', 'sidlo' => $sidlo]);
    }

    public function testStreetWithHouseAndOrientationNumber(): void
    {
        $n = $this->normalize(['nazevUlice' => 'Vinohradská', 'cisloDomovni' => 1234, 'cisloOrientacni' => 56, 'nazevObce' => 'Praha']);
        self::assertSame('Vinohradská 1234/56', $n['street']);
        self::assertSame('Praha', $n['city']);
    }

    public function testOrientationLetterIsKept(): void
    {
        $n = $this->normalize(['nazevUlice' => 'Masarykova', 'cisloDomovni' => 10, 'cisloOrientacni' => 3, 'cisloOrientacniPismeno' => 'a']);
        self::assertSame('Masarykova 10/3a', $n['street']);
        self::assertSame('3a', $n['street_number_orient']);
    }

    public function testDistrictWithoutStreetsUsesPartOfMunicipality(): void
    {
        $n = $this->normalize(['nazevCastiObce' => 'Lhotka', 'cisloDomovni' => 42, 'nazevObce' => 'Frýdek-Místek', 'psc' => 73801]);
        self::assertSame('Lhotka 42', $n['street']);
        self::assertSame('Frýdek-Místek', $n['city']);
        self::assertSame('738 01', $n['zip']);
    }

    public function testMissingStreetAndOrientationRecoveredFromText(): void
    {
        $n = $this->normalize([
            'nazevCastiObce' => 'Předměstí', 'cisloDomovni' => 134, 'nazevObce' => 'Mladá Boleslav', 'psc' => 29301,
            'textovaAdresa' => 'U Rybníka 134/2, Předměstí, 29301 Mladá Boleslav',
        ]);
        self::assertSame('U Rybníka 134/2', $n['street']);
        self::assertSame('134', $n['street_number_pop']);
        self::assertSame('2', $n['street_number_orient']);
        self::assertSame('Mladá Boleslav', $n['city']);
        self::assertSame('293 01', $n['zip']);
    }

    public function testTextOnlyCompletesConsistentStructuredData(): void
    {
        $base = ['cisloDomovni' => 42, 'nazevCastiObce' => 'Lhota'];
        $n = $this->normalize($base + ['nazevUlice' => '28. října', 'textovaAdresa' => '28. října 42 / 7a, Lhota']);
        self::assertSame('28. října 42/7a', $n['street']);
        self::assertSame('7a', $n['street_number_orient']);
        foreach (['Stará 12/8, Lhota', 'č.p. 42, 12345 Lhota', '12345 Lhota'] as $text) {
            self::assertSame('Lhota 42', $this->normalize($base + ['textovaAdresa' => $text])['street']);
        }
        $n = $this->normalize($base + ['nazevUlice' => 'Hlavní', 'textovaAdresa' => 'Jiná 42/7']);
        self::assertSame('Hlavní 42', $n['street']);
        self::assertSame('', $n['street_number_orient']);
    }

    public function testStreetNameWinsOverPartOfMunicipality(): void
    {
        $n = $this->normalize(['nazevUlice' => 'Hlavní', 'nazevCastiObce' => 'Lhotka', 'cisloDomovni' => 7]);
        self::assertSame('Hlavní 7', $n['street']);
    }
}
