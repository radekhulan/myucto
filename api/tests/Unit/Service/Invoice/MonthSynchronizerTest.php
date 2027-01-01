<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Invoice;

use MyInvoice\Service\Invoice\MonthSynchronizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthSynchronizerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function cases(): iterable
    {
        yield 'měsíc' => ['Hosting 12/2026', '2027-01-01', 'Hosting 1/2027'];
        yield 'měsíc s nulou' => ['Hosting 05/2026', '2027-01-01', 'Hosting 01/2027'];
        yield 'rok první' => ['Hosting 2026-12', '2027-01-01', 'Hosting 2027-01'];
        yield 'tečka' => ['Hosting 12.2026', '2027-01-01', 'Hosting 1.2027'];

        yield 'roční rozsah' => ['Licence 01/2026 - 12/2026', '2027-01-01', 'Licence 01/2027 - 12/2027'];
        yield 'roční rozsah uprostřed roku' => ['Licence 01/2026 - 12/2026', '2027-04-01', 'Licence 01/2027 - 12/2027'];
        yield 'rozsah přes přelom roku' => ['Licence 04/2026 – 03/2027', '2027-04-01', 'Licence 04/2027 – 03/2028'];
        yield 'čtvrtletí zpětně' => ['Servis 10/2026 - 12/2026', '2027-03-31', 'Servis 1/2027 - 3/2027'];
        yield 'čtvrtletí téhož období' => ['Servis 10/2026 - 12/2026', '2026-12-31', 'Servis 10/2026 - 12/2026'];
        yield 'rozsah do minulosti' => ['Servis 10/2026 - 12/2026', '2026-08-01', 'Servis 7/2026 - 9/2026'];
        yield 'pololetí s nulou' => ['Servis 07/2026 - 12/2026', '2027-01-31', 'Servis 01/2027 - 06/2027'];
        yield 'rozsah bez mezer' => ['Licence 01/2026-12/2026', '2027-01-01', 'Licence 01/2027-12/2027'];
        yield 'rozsah slovy' => ['Licence od 1/2026 do 12/2026', '2027-01-01', 'Licence od 1/2027 do 12/2027'];
        yield 'rozsah ISO' => ['Licence 2026-01 - 2026-12', '2027-01-01', 'Licence 2027-01 - 2027-12'];

        yield 'Q před číslem' => ['Servis Q1/2026', '2027-04-01', 'Servis Q2/2027'];
        yield 'Q za číslem' => ['Servis 1Q/2026', '2027-04-01', 'Servis 2Q/2027'];
        yield 'Q s mezerou' => ['Servis Q4 2026', '2027-01-01', 'Servis Q1 2027'];

        yield 'číslo smlouvy' => ['Smlouva č. 12/2024', '2027-01-01', 'Smlouva č. 12/2024'];
        yield 'číslo smlouvy a období' => ['Dle smlouvy číslo 12/2024 za 12/2026', '2027-01-01', 'Dle smlouvy číslo 12/2024 za 1/2027'];
        yield 'rozsah plných dat' => ['Licence 1. 1. 2026 - 31. 12. 2026', '2027-01-01', 'Licence 1. 1. 2026 - 31. 12. 2026'];
        yield 'plné datum' => ['Dodáno 20.5.2026 a 2026-05-15', '2027-01-01', 'Dodáno 20.5.2026 a 2026-05-15'];
        yield 'dvojice roků' => ['Sezóna 2026/2027', '2027-01-01', 'Sezóna 2026/2027'];
        yield 'neplatný měsíc' => ['Díl 13/2026', '2027-01-01', 'Díl 13/2026'];
    }

    #[DataProvider('cases')]
    public function testSync(string $text, string $date, string $expected): void
    {
        $target = new \DateTimeImmutable($date);
        $synced = MonthSynchronizer::syncTo($text, $target);
        self::assertSame($expected, $synced);
        self::assertSame($expected, MonthSynchronizer::syncTo($synced, $target), 'opakovaná synchronizace nic nezmění');
    }
}
