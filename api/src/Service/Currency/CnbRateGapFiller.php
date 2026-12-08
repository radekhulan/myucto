<?php

declare(strict_types=1);

namespace MyInvoice\Service\Currency;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Prevence děr v historii kurzů ČNB na instanci: kurzy měn, které instance používá, za
 * aktuální a předchozí rok. Volá ji denní cron (`api/bin/cron-cnb-rates.php`), krok po
 * migracích (`api/bin/backfill-cnb-rates.php --gaps`, spouští ho `migrate.php` i aktualizace)
 * a Diagnostika (jen {@see coverage()}, bez sítě).
 *
 * Proč: denní cron doplňuje jen posledních 30 dní od zřízení instance a ad-hoc cache jen dny,
 * které někdo potřeboval. Doklad z dřívější části roku nebo převod účetnictví pak nemá kurz.
 * Doplnění jde přes roční soubory ČNB ({@see CnbRateHistory::ensure()}): jeden požadavek
 * na rok, uložené kurzy se nepřepisují.
 *
 * {@see fill()} nikdy nevyhodí výjimku: výpadek sítě nebo chyba databáze skončí v reportu,
 * cron ani aktualizace kvůli kurzům nespadnou.
 */
final class CnbRateGapFiller
{
    public function __construct(
        private readonly Connection $db,
        private readonly CnbRateHistory $history,
    ) {}

    /**
     * Hlídané období: od 1. 1. předchozího roku do dneška.
     *
     * @return array{string,string}
     */
    public static function period(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        return [((int) $today->format('Y') - 1) . '-01-01', $today->format('Y-m-d')];
    }

    /**
     * Cizí měny, které instance používá (měny firem a valutové pokladny) a ČNB je v období
     * vyhlašuje. Měna bez jediného kurzu v období, ve kterém jiné měny kurz mají (zrušená
     * HRK), se nehlídá: jinak by svítila v Diagnostice napořád a cron by každý den stahoval
     * roční soubor marně. Prázdné období (cron ještě neběžel) hlídá všechny měny.
     *
     * @return list<string>
     */
    public function currencies(string $from, string $to): array
    {
        $pdo = $this->db->pdo();
        $codes = array_map('strval', $pdo->query(
            "SELECT code FROM currencies WHERE code <> 'CZK'
             UNION SELECT currency_code FROM cash_registers WHERE currency_code <> 'CZK'"
        )->fetchAll(\PDO::FETCH_COLUMN));
        $codes = array_values(array_unique(array_filter(
            array_map(static fn (string $c): string => strtoupper(trim($c)), $codes),
            static fn (string $c): bool => preg_match('/^[A-Z]{3}$/D', $c) === 1,
        )));
        sort($codes);
        if ($codes === []) {
            return [];
        }
        $stmt = $pdo->prepare('SELECT DISTINCT currency_code FROM exchange_rates WHERE rate_date >= ? AND rate_date <= ?');
        $stmt->execute([$from, $to]);
        $published = array_fill_keys(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)), true);
        if ($published === []) {
            return $codes;
        }
        return array_values(array_filter($codes, static fn (string $c): bool => isset($published[$c])));
    }

    /**
     * Pokrytí hlídaného období jen z databáze (Diagnostika).
     *
     * @param list<string>|null $currencies null = měny instance ({@see currencies()})
     */
    public function coverage(?\DateTimeImmutable $today = null, ?array $currencies = null): CnbRateCoverage
    {
        [$from, $to] = self::period($today);
        return $this->history->coverage($currencies ?? $this->currencies($from, $to), $from, $to);
    }

    /**
     * Doplní mezery hlídaného období z ročních souborů ČNB. Report pro cron a krok po
     * aktualizaci: `gap_days` = pracovní dny bez kurzu před během, `fetched_days` = doplněné
     * dny, `missing_days` = co chybí po běhu, `failed_years` = roky, jejichž stažení selhalo,
     * `error` = neočekávaná chyba (běh ji jen zapíše).
     *
     * @param list<string>|null $currencies null = měny instance ({@see currencies()})
     * @return array{from:string,to:string,currencies:list<string>,gap_days:int,fetched_days:int,missing_days:int,fetched_years:list<int>,failed_years:list<int>,missing:string,error:?string}
     */
    public function fill(?\DateTimeImmutable $today = null, ?array $currencies = null, bool $apply = true): array
    {
        [$from, $to] = self::period($today);
        $report = [
            'from' => $from,
            'to' => $to,
            'currencies' => [],
            'gap_days' => 0,
            'fetched_days' => 0,
            'missing_days' => 0,
            'fetched_years' => [],
            'failed_years' => [],
            'missing' => '',
            'error' => null,
        ];
        try {
            $codes = $currencies ?? $this->currencies($from, $to);
            $report['currencies'] = $codes;
            $before = $this->history->coverage($codes, $from, $to);
            $report['gap_days'] = self::missingDayCount($before);
            $after = $before;
            if (!$before->complete() && $apply) {
                $after = $this->history->ensure($codes, $from, $to);
                $report['fetched_days'] = $after->fetchedDays;
                $report['fetched_years'] = $after->fetchedYears;
                $report['failed_years'] = $after->failedYears;
            }
            $report['missing_days'] = self::missingDayCount($after);
            $report['missing'] = $after->describeMissing();
        } catch (\Throwable $e) {
            $report['error'] = $e->getMessage();
        }
        return $report;
    }

    /** Počet pracovních dnů, ke kterým chybí kurz aspoň jedné měny. */
    public static function missingDayCount(CnbRateCoverage $coverage): int
    {
        $days = [];
        foreach ($coverage->missing as $dates) {
            $days += array_fill_keys($dates, true);
        }
        return count($days);
    }
}
