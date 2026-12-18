<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Report\CzechWorkingDays;

/**
 * Historie denních kurzů ČNB v `exchange_rates`: pokrytí, doplnění z ročních souborů ČNB
 * a dohledání kurzu k datu. Jediná cesta, kterou převody z jiných programů, cron, aktualizace
 * a Diagnostika s historií kurzů pracují.
 *
 * Proč: tabulka se plní ad-hoc cache prvního dotazu ({@see CnbExchangeRateClient}) a denním
 * cronem od zřízení instance. Převod účetnictví za starší období pak dostal kurz jen pro dny,
 * které někdo náhodou dřív potřeboval, a jeho výsledek (počáteční stav měnového účtu,
 * kontrola změny měny dokladu) závisel na obsahu cache. {@see ensure()} chybějící roky
 * doplní jedním požadavkem na rok, {@see coverage()} řekne bez sítě, co chybí.
 *
 * Pokrytí: ke každému pracovnímu dni období ({@see CzechWorkingDays}) musí existovat kurz
 * dané měny. Víkend a svátek ČNB nevyhlašuje, ty kryje kurz posledního vyhlášeného dne
 * ({@see rateOn()}). Den, který ČNB nevyhlásila, ačkoli to byl pracovní den, pozná pokrytí
 * podle staženého ročního souboru: co v něm není, ČNB nevyhlásila, a chybou to není.
 */
final class CnbRateHistory
{
    /** Kolik dní zpět smí lookup sáhnout pro kurz víkendu a svátku (shodně s {@see CnbExchangeRateClient}). */
    public const FALLBACK_DAYS = 7;

    /**
     * Měny denního kurzovního lístku ČNB (včetně zrušených). Měna, která v tabulce kurzů
     * ještě nikdy nebyla a není tady, se považuje za měnu, kterou ČNB nevyhlašuje.
     */
    private const CNB_DAILY_CURRENCIES = [
        'AUD', 'BGN', 'BRL', 'CAD', 'CHF', 'CNY', 'CYP', 'DKK', 'EEK', 'EUR', 'GBP', 'HKD', 'HRK', 'HUF',
        'IDR', 'ILS', 'INR', 'ISK', 'JPY', 'KRW', 'LTL', 'LVL', 'MTL', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP',
        'PLN', 'RON', 'RUB', 'SEK', 'SGD', 'SIT', 'SKK', 'THB', 'TRY', 'USD', 'XDR', 'ZAR',
    ];

    /**
     * První den, kdy ČNB měnu vyhlásila, u měn zavedených po roce 1991. Před ním kurz
     * neexistuje a chybějící den mezerou není ani bez staženého ročního souboru: převod
     * agendy vedené od devadesátých let jinak chtěl EUR i za roky 1997-1998 (#573).
     */
    private const FIRST_PUBLISHED = ['EUR' => '1999-01-04'];

    /** @var array<int,array{days:array<string,array<string,float>>}|null> rok => stažený soubor (null = selhalo) */
    private array $fetched = [];

    public function __construct(
        private readonly Connection $db,
        private readonly CnbYearRateSource $source,
        private readonly ?Config $config = null,
    ) {}

    /**
     * Roční soubor ČNB. Hodnota platí pro NÁSOBITELE z hlavičky (100 JPY), vrací se kurz
     * na 1 jednotku zaokrouhlený na 6 míst (shodně s {@see CnbExchangeRateClient::parse()}).
     * Prázdná buňka = měna ten den nevyhlášena.
     *
     * @return array{status:'ok',days:array<string,array<string,float>>,lines:int}|array{status:'bad_header'|'no_currency'}
     */
    public static function parseYear(string $body): array
    {
        $lines = preg_split('/\R/', trim($body)) ?: [];
        $head = array_shift($lines);
        if (!is_string($head) || !str_contains($head, '|')) {
            return ['status' => 'bad_header'];
        }
        $meta = [];
        foreach (array_slice(explode('|', $head), 1) as $i => $col) {
            if (preg_match('/^\s*(\d+)\s+([A-Z]{3})\s*$/', $col, $m) === 1) {
                $meta[$i] = ['amount' => (int) $m[1], 'code' => $m[2]];
            }
        }
        if ($meta === []) {
            return ['status' => 'no_currency'];
        }
        $days = [];
        $count = 0;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = explode('|', $line);
            $date = \DateTimeImmutable::createFromFormat('!d.m.Y', trim($parts[0]));
            if ($date === false) {
                continue;
            }
            $count++;
            $key = $date->format('Y-m-d');
            $days[$key] ??= [];
            foreach ($meta as $i => $cur) {
                $val = (float) str_replace([' ', ','], ['', '.'], trim($parts[$i + 1] ?? ''));
                if ($val <= 0 || $cur['amount'] <= 0) {
                    continue;
                }
                $days[$key][$cur['code']] = round($val / $cur['amount'], 6);
            }
        }
        return ['status' => 'ok', 'days' => $days, 'lines' => $count];
    }

    /**
     * Stáhne roční soubor a (s `$apply`) uloží jeho kurzy. Obsluha `api/bin/backfill-cnb-rates.php`
     * (přepíše uložené hodnoty hodnotami ČNB). `$overwrite = false` jen doplní chybějící dny
     * a uložené kurzy nechá beze změny: doplnění pro převod nesmí změnit kurz, se kterým už
     * instance počítala.
     *
     * @return array{status:'ok'|'failed'|'bad_header'|'no_currency',days:int,rows:int}
     */
    public function backfillYear(int $year, ?string $onlyCurrency = null, bool $apply = true, bool $overwrite = true): array
    {
        $body = $this->source->fetchYear($year);
        if ($body === null) {
            return ['status' => 'failed', 'days' => 0, 'rows' => 0];
        }
        $parsed = self::parseYear($body);
        if ($parsed['status'] !== 'ok') {
            return ['status' => $parsed['status'], 'days' => 0, 'rows' => 0];
        }
        $days = $parsed['days'];
        if ($onlyCurrency !== null) {
            $days = array_map(static fn (array $rates): array => array_intersect_key($rates, [$onlyCurrency => true]), $days);
        }
        $rows = array_sum(array_map('count', $days));
        if ($apply) {
            $this->save($days, $overwrite);
            if ($onlyCurrency === null) {
                $this->fetched[$year] = ['days' => $parsed['days']];
            }
        }
        return ['status' => 'ok', 'days' => $parsed['lines'], 'rows' => $rows];
    }

    /**
     * Pokrytí měn v období jen z databáze, bez sítě (náhled převodu, Diagnostika).
     *
     * @param list<string> $currencies
     */
    public function coverage(array $currencies, string $from, string $to): CnbRateCoverage
    {
        [$codes, $from, $to] = self::normalize($currencies, $from, $to);
        if ($codes === [] || $from > $to) {
            return new CnbRateCoverage($codes, $from, $to, [], [], 0, 0);
        }
        $present = $this->present($codes, $from, $to);
        [$missing, $unknown] = $this->gaps($codes, $from, $to, $present);
        return new CnbRateCoverage($codes, $from, $to, $missing, $unknown, self::dayCount($present), 0);
    }

    /**
     * Pokrytí s doplněním: roky, ve kterých chybí kurz, stáhne z ročního souboru ČNB (jeden
     * požadavek na rok, uloží všechny měny) a pokrytí spočítá znovu. Volá se jen z úlohy
     * na pozadí (příprava a běh převodu, cron, aktualizace), nikdy z HTTP požadavku.
     *
     * @param list<string> $currencies
     */
    public function ensure(array $currencies, string $from, string $to): CnbRateCoverage
    {
        [$codes, $from, $to] = self::normalize($currencies, $from, $to);
        if ($codes === [] || $from > $to) {
            return new CnbRateCoverage($codes, $from, $to, [], [], 0, 0);
        }
        $before = $this->present($codes, $from, $to);
        [$missing, $unknown] = $this->gaps($codes, $from, $to, $before);
        if ($missing === [] && $unknown === []) {
            return new CnbRateCoverage($codes, $from, $to, [], [], self::dayCount($before), 0);
        }
        if ($missing === []) {
            return new CnbRateCoverage($codes, $from, $to, [], $unknown, self::dayCount($before), 0);
        }
        $years = [];
        foreach (array_merge(...array_values($missing)) as $date) {
            $years[(int) substr($date, 0, 4)] = true;
        }
        $fetchedYears = $failedYears = [];
        foreach (array_keys($years) as $year) {
            if (($this->fetched[$year] ?? null) !== null) {
                // Roční soubor už je stažený, ale kurzy z něj v tabulce chybí (zápis vrátila
                // transakce zkoušky nanečisto): doplní se z paměti bez dalšího požadavku.
                $this->save($this->fetched[$year]['days'], false);
            } elseif (!array_key_exists($year, $this->fetched) || $this->fetched[$year] === null) {
                // Demo nesmí generovat odchozí provoz (shodně s CnbExchangeRateClient).
                if ($this->isDemo() || $this->backfillYear($year, overwrite: false)['status'] !== 'ok') {
                    $this->fetched[$year] = null;
                }
            }
            if ($this->fetched[$year] === null) {
                $failedYears[] = $year;
            } else {
                $fetchedYears[] = $year;
            }
        }
        sort($fetchedYears);
        sort($failedYears);
        $after = $this->present($codes, $from, $to);
        [$missing, $unknown] = $this->gaps($codes, $from, $to, $after);
        return new CnbRateCoverage($codes, $from, $to, $missing, $unknown,
            self::dayCount($before), self::dayCount($after) - self::dayCount($before), $fetchedYears, $failedYears);
    }

    /**
     * Kurz ČNB měny k datu z uložených kurzů: vyhlášený v ten den, jinak poslední vyhlášený
     * nejvýš {@see FALLBACK_DAYS} dní před ním (víkend, svátek). Bez dotazu na ČNB; null =
     * kurz chybí a volající s ním musí zacházet jako s chybějícím, ne jako s nulou.
     */
    public function rateOn(string $currency, string $date): ?float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT rate FROM exchange_rates WHERE currency_code = ? AND rate_date <= ? AND rate_date >= ? ORDER BY rate_date DESC LIMIT 1'
        );
        $stmt->execute([strtoupper(trim($currency)), $date,
            (new \DateTimeImmutable($date))->modify('-' . self::FALLBACK_DAYS . ' days')->format('Y-m-d')]);
        $rate = $stmt->fetchColumn();
        return $rate !== false && (float) $rate > 0 ? (float) $rate : null;
    }

    /**
     * Uložené kurzy měny v rozsahu dnů (jen vyhlášené dny, bez dopočtu víkendů).
     *
     * @return array<string,float> den => kurz za jednotku
     */
    public function ratesBetween(string $currency, string $from, string $to): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT rate_date, rate FROM exchange_rates WHERE currency_code = ? AND rate_date >= ? AND rate_date <= ? ORDER BY rate_date');
        $stmt->execute([strtoupper(trim($currency)), $from, $to]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$date, $rate]) {
            $out[(string) $date] = (float) $rate;
        }
        return $out;
    }

    /**
     * Den, od kterého převod období potřebuje kurzy: týden před posledním dnem předchozího
     * období (počáteční stav k poslednímu dni předchozího roku, víkend a svátky před ním).
     */
    public static function requiredFrom(string $periodStart): string
    {
        return (new \DateTimeImmutable($periodStart))->modify('-1 day')
            ->modify('-' . self::FALLBACK_DAYS . ' days')->format('Y-m-d');
    }

    /**
     * @param list<string> $currencies
     * @return array{list<string>,string,string}
     */
    private static function normalize(array $currencies, string $from, string $to): array
    {
        $codes = [];
        foreach ($currencies as $code) {
            $code = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z]{3}$/D', $code) === 1 && $code !== 'CZK') {
                $codes[$code] = true;
            }
        }
        $codes = array_keys($codes);
        sort($codes);
        // Dnešní kurz ČNB vyhlašuje odpoledne: do pokrytí patří jen dny do včerejška.
        $yesterday = (new \DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
        return [$codes, $from, min($to, $yesterday)];
    }

    /**
     * @param list<string> $codes
     * @return array<string,array<string,true>> měna => dny s kurzem
     */
    private function present(array $codes, string $from, string $to): array
    {
        $in = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT currency_code, rate_date FROM exchange_rates
              WHERE currency_code IN ({$in}) AND rate_date >= ? AND rate_date <= ? AND rate > 0"
        );
        $stmt->execute([...$codes, $from, $to]);
        $out = array_fill_keys($codes, []);
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$code, $date]) {
            $out[(string) $code][(string) $date] = true;
        }
        return $out;
    }

    /**
     * @param list<string> $codes
     * @param array<string,array<string,true>> $present
     * @return array{array<string,list<string>>,list<string>}
     */
    private function gaps(array $codes, string $from, string $to, array $present): array
    {
        $known = $this->knownCurrencies($codes);
        $missing = $unknown = [];
        foreach ($codes as $code) {
            if (!isset($known[$code]) && !$this->publishedInFetched($code)) {
                if (!in_array($code, self::CNB_DAILY_CURRENCIES, true) || $this->fetchedCovers($from, $to)) {
                    $unknown[] = $code;
                    continue;
                }
            }
            $dates = [];
            $first = self::FIRST_PUBLISHED[$code] ?? null;
            for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
                $key = $d->format('Y-m-d');
                if (isset($present[$code][$key]) || !CzechWorkingDays::isWorkingDay($d) || ($first !== null && $key < $first)) {
                    continue;
                }
                $year = (int) $d->format('Y');
                if (isset($this->fetched[$year]) && !isset($this->fetched[$year]['days'][$key][$code])) {
                    // Roční soubor ČNB ten den (nebo měnu ten den) nemá: ČNB nevyhlásila.
                    continue;
                }
                $dates[] = $key;
            }
            if ($dates !== []) {
                $missing[$code] = $dates;
            }
        }
        return [$missing, $unknown];
    }

    /**
     * @param list<string> $codes
     * @return array<string,true>
     */
    private function knownCurrencies(array $codes): array
    {
        $in = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT currency_code FROM exchange_rates WHERE currency_code IN ({$in})");
        $stmt->execute($codes);
        return array_fill_keys(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
    }

    private function publishedInFetched(string $code): bool
    {
        foreach ($this->fetched as $file) {
            foreach ($file['days'] ?? [] as $rates) {
                if (isset($rates[$code])) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Stáhly se roční soubory všech let období? */
    private function fetchedCovers(string $from, string $to): bool
    {
        for ($y = (int) substr($from, 0, 4); $y <= (int) substr($to, 0, 4); $y++) {
            if (!isset($this->fetched[$y])) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,array<string,true>> $present */
    private static function dayCount(array $present): int
    {
        $days = [];
        foreach ($present as $dates) {
            $days += $dates;
        }
        return count($days);
    }

    /** @param array<string,array<string,float>> $days */
    private function save(array $days, bool $overwrite): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare($overwrite
            ? 'INSERT INTO exchange_rates (rate_date, currency_code, rate)
             VALUES (:d, :c, :r)
             ON DUPLICATE KEY UPDATE rate = VALUES(rate), fetched_at = CURRENT_TIMESTAMP'
            : 'INSERT INTO exchange_rates (rate_date, currency_code, rate)
             VALUES (:d, :c, :r)
             ON DUPLICATE KEY UPDATE rate = rate');
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            foreach ($days as $date => $rates) {
                foreach ($rates as $code => $rate) {
                    $stmt->execute([':d' => $date, ':c' => $code, ':r' => $rate]);
                }
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function isDemo(): bool
    {
        return (bool) ($this->config?->get('demo.enabled', false) ?? false);
    }
}
