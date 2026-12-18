<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Service\Currency\CnbYearRateSource;
use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Falešný roční kurzovní lístek ČNB pro testy: syntetické kurzy na každý pracovní den roku
 * (EUR 25 + den v roce / 1000, USD 22 + …, JPY za 100 jednotek), nebo výpadek sítě.
 * Počítá volání, test tak ověří, že převod bez cizích měn síť nevolá.
 */
final class FakeCnbYearRateSource implements CnbYearRateSource
{
    /** @var list<int> */
    public array $calls = [];

    /** @var array<string,array<string,float>> den => měna => kurz za jednotku, který lístek vyhlásil */
    public array $supplied = [];

    /**
     * @param bool $fail každé stažení selže (síť nedostupná)
     * @param list<string> $unpublished pracovní dny (Y-m-d), které ČNB nevyhlásila
     */
    public function __construct(
        private readonly bool $fail = false,
        private readonly array $unpublished = [],
    ) {}

    public function fetchYear(int $year): ?string
    {
        $this->calls[] = $year;
        if ($this->fail) {
            return null;
        }
        $lines = ['Datum|1 EUR|1 USD|100 JPY'];
        $today = new \DateTimeImmutable('today');
        for ($d = new \DateTimeImmutable("{$year}-01-01"); (int) $d->format('Y') === $year && $d < $today; $d = $d->modify('+1 day')) {
            if (!CzechWorkingDays::isWorkingDay($d) || in_array($d->format('Y-m-d'), $this->unpublished, true)) {
                continue;
            }
            $key = $d->format('Y-m-d');
            $usd = self::usd($key);
            $jpy = round(15 + (int) $d->format('z') / 1000, 3);
            $this->supplied[$key] = ['EUR' => self::eur($key), 'USD' => $usd, 'JPY' => round($jpy / 100, 6)];
            $lines[] = sprintf('%s|%s|%s|%s', $d->format('d.m.Y'), self::num(self::eur($key)), self::num($usd), self::num($jpy));
        }
        return implode("\n", $lines) . "\n";
    }

    /** Syntetický kurz EUR ke dni, který falešný lístek vyhlásí. */
    public static function eur(string $date): float
    {
        return round(25 + (int) (new \DateTimeImmutable($date))->format('z') / 1000, 3);
    }

    /** Syntetický kurz USD ke dni, který falešný lístek vyhlásí. */
    public static function usd(string $date): float
    {
        return round(22 + (int) (new \DateTimeImmutable($date))->format('z') / 1000, 3);
    }

    private static function num(float $value): string
    {
        return str_replace('.', ',', number_format($value, 3, '.', ''));
    }
}
