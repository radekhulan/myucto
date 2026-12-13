<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\Service\Currency\CnbRateCoverage;
use MyInvoice\Service\Currency\CnbRateHistory;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;

/**
 * Kurzy ČNB pro převod z jiného programu: jediná cesta, kterou převody kurzy připravují,
 * kontrolují a čtou (hlídá to `MigrationExchangeRateSourceGuardTest`).
 *
 * Výsledek převodu nesmí záviset na tom, jaké kurzy jsou náhodou v `exchange_rates`
 * (cache prvního dotazu, cron od zřízení instance). Proto:
 *  - příprava (job zpracování exportu a začátek převodu na pozadí) z exportu zjistí měny
 *    a období ({@see requirement()}) a chybějící roky stáhne z ČNB ({@see ensure()});
 *  - kontrola před převodem bez kurzů vrátí blokující chybu `fx_rates_missing`
 *    ({@see preflight()}): zkouška nanečisto ani ostrý převod se nespustí;
 *  - místa převodu, která kurz čtou, dostanou null místo kurzu jiného dne ({@see rateOn()}).
 * Převod bez cizích měn se kurzy nezabývá: žádná síť, žádná zpráva.
 */
final class MigrationExchangeRates
{
    public const CODE_MISSING = 'fx_rates_missing';
    public const CODE_PENDING = 'fx_rates_pending';
    public const CODE_COVERAGE = 'fx_rates_coverage';
    public const CODE_UNKNOWN = 'fx_rates_currency_unknown';

    /** Kolik posledních dní kurzů náhled neposuzuje ({@see check()}). */
    private const PREVIEW_GRACE_DAYS = 7;

    public function __construct(private readonly CnbRateHistory $history) {}

    /**
     * Potřebné kurzy převodu: měny exportu (doklady, bankovní účty, pokladny) a období od
     * týdne před posledním dnem předchozího období (počáteční stavy, víkendy a svátky na
     * přelomu roku; u dokladů staršího data od nich) až do dneška. Do dneška proto, že
     * kontroly převodu (saldo, peněžní deník, kontrola změny měny dokladu) počítají stav
     * k dnešku, nejen k poslednímu dokladu exportu.
     *
     * @param iterable<string|null> $currencies měny dokladů, bankovních účtů a pokladen
     * @param string $periodStart první den převáděného období (u hospodářského roku jeho začátek)
     * @param iterable<string|null> $dates data dokladů a pohybů (stačí nejstarší)
     * @return array{currencies:list<string>,from:string,to:string}
     */
    public static function requirement(iterable $currencies, string $periodStart, iterable $dates = []): array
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
        $from = $periodStart;
        foreach ($dates as $date) {
            $date = substr(trim((string) $date), 0, 10);
            // ČNB vyhlašuje kurzy od roku 1991, starší datum je chyba zdroje, ne potřeba kurzu.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 && $date < $from && $date >= '1991-01-01') {
                $from = $date;
            }
        }
        return ['currencies' => $codes, 'from' => CnbRateHistory::requiredFrom($from), 'to' => date('Y-m-d')];
    }

    /**
     * Doplní chybějící kurzy z ČNB (síť). Jen z úlohy na pozadí, nikdy z HTTP požadavku.
     *
     * @param array{currencies:list<string>,from:string,to:string} $requirement
     */
    public function ensure(array $requirement): CnbRateCoverage
    {
        if ($requirement['currencies'] === []) {
            return CnbRateCoverage::none();
        }
        return $this->history->ensure($requirement['currencies'], $requirement['from'], $requirement['to']);
    }

    /**
     * Pokrytí z databáze bez sítě (náhled průvodce). Posledních {@see PREVIEW_GRACE_DAYS} dní
     * náhled neposuzuje: kurzy posledních dnů doplní převod na pozadí těsně před spuštěním
     * a náhled exportu nahraného před pár dny by jinak bez denního cronu převod zablokoval.
     *
     * @param array{currencies:list<string>,from:string,to:string} $requirement
     */
    public function check(array $requirement): CnbRateCoverage
    {
        if ($requirement['currencies'] === []) {
            return CnbRateCoverage::none();
        }
        $to = min($requirement['to'], (new \DateTimeImmutable('today'))->modify('-' . self::PREVIEW_GRACE_DAYS . ' days')->format('Y-m-d'));
        return $this->history->coverage($requirement['currencies'], $requirement['from'], max($to, $requirement['from']));
    }

    /**
     * Zprávy kontroly před převodem. Chybějící kurzy po pokusu o doplnění (`$attempted`)
     * jsou blokující chyba; v náhledu exportu, pro který příprava kurzy ještě nestahovala,
     * jen informace, že je převod stáhne (a bez nich se nespustí).
     *
     * @return list<array{level:string,code:string,message:string,context:array<string,mixed>}>
     */
    public static function preflight(CnbRateCoverage $coverage, bool $attempted = true): array
    {
        if ($coverage->isEmpty()) {
            return [];
        }
        $out = [];
        $context = $coverage->toArray();
        if ($coverage->unknown !== []) {
            $out[] = ['level' => 'info', 'code' => self::CODE_UNKNOWN, 'message' => sprintf(
                'Měnu %s ČNB v denním kurzovním lístku nevyhlašuje. Doklady v ní převod převezme s kurzem ze zdrojového programu, kontrolu proti kurzu ČNB pro ni neprovede.',
                implode(', ', $coverage->unknown)), 'context' => $context];
        }
        if (!$coverage->complete()) {
            $period = CnbRateCoverage::czDate($coverage->from) . ' - ' . CnbRateCoverage::czDate($coverage->to);
            if (!$attempted) {
                $out[] = ['level' => 'info', 'code' => self::CODE_PENDING, 'message' => sprintf(
                    'Převod potřebuje kurzy ČNB pro %s za období %s. V databázi zatím chybí (%s); převod je před spuštěním stáhne z ČNB. Když se stažení nepodaří, převod se nespustí.',
                    implode(', ', array_keys($coverage->missing)), $period, $coverage->describeMissing()), 'context' => $context];
                return $out;
            }
            $out[] = ['level' => 'error', 'code' => self::CODE_MISSING, 'message' => sprintf(
                'Chybí kurzy ČNB pro %s za období %s (%s). Bez nich by převod nedopočítal počáteční stavy účtů v cizí měně a kontroly přepočtu do Kč, proto se nespustí. Kurzy se nepodařilo stáhnout z ČNB: ověřte, že server má přístup na api.cnb.cz nebo www.cnb.cz, a export zpracujte nebo převod spusťte znovu, případně kurzy doplňte příkazem `%s`.',
                implode(', ', array_keys($coverage->missing)), $period, $coverage->describeMissing(), $coverage->backfillCommand()), 'context' => $context];
            return $out;
        }
        $out[] = ['level' => 'info', 'code' => self::CODE_COVERAGE, 'message' => self::coverageText($coverage), 'context' => $context];
        return $out;
    }

    /**
     * Informační zprávy kurzů (pokrytí, měna mimo kurzovní lístek) do protokolu převodu;
     * chyby zapíše smyčka kontroly před převodem zdroje.
     *
     * @param list<array{level:string,code:string,message:string,context:array<string,mixed>}> $messages
     */
    public static function protocolInfo(ImportProtocol $protocol, string $step, array $messages): void
    {
        foreach ($messages as $m) {
            if ($m['level'] === 'info') {
                $protocol->info($step, $m['code'], $m['message'], $m['context']);
            }
        }
    }

    /** Text pokrytí do protokolu: měny, období, dny z uložených kurzů a doplněné stažením. */
    public static function coverageText(CnbRateCoverage $coverage): string
    {
        $text = sprintf('Kurzy ČNB pro %s za období %s - %s jsou úplné: %d dnů z uložených kurzů',
            implode(', ', $coverage->currencies), CnbRateCoverage::czDate($coverage->from), CnbRateCoverage::czDate($coverage->to),
            $coverage->cachedDays);
        if ($coverage->fetchedDays > 0) {
            $text .= sprintf(', %d dnů doplněno stažením z ČNB (rok %s)', $coverage->fetchedDays, implode(', ', $coverage->fetchedYears));
        }
        return $text . '.';
    }

    /**
     * Pojistka kontrol, které změnu ověřují porovnáním stavu před a po (změna měny dokladu:
     * peněžní deník, saldo a přecenění počítají v Kč kurzem ČNB). Bez kurzu by porovnání
     * obou stavů vyšlo stejně a změnu by pustilo, proto chybějící kurz změnu ZAMÍTÁ.
     * Vrací důvod zamítnutí, nebo null, když jsou kurzy měn úplné od týdne před `$from`
     * do `$to` (nejdéle do včerejška). Jen z databáze, bez sítě.
     *
     * @param iterable<string|null> $currencies
     */
    public function verificationGap(iterable $currencies, string $from, string $to): ?string
    {
        $requirement = self::requirement($currencies, $from);
        if ($requirement['currencies'] === []) {
            return null;
        }
        $coverage = $this->history->coverage($requirement['currencies'],
            (new \DateTimeImmutable($from))->modify('-' . CnbRateHistory::FALLBACK_DAYS . ' days')->format('Y-m-d'), max($to, $from));
        if ($coverage->complete()) {
            return null;
        }
        return sprintf('Chybí kurzy ČNB (%s), změnu měny proto nejde ověřit proti peněžnímu deníku, saldu a kurzovým rozdílům a doklad zůstává beze změny. Doplňte kurzy příkazem `%s` a opravu spusťte znovu.',
            $coverage->describeMissing(), $coverage->backfillCommand());
    }

    /**
     * Uložené kurzy měny v rozsahu dnů (jen vyhlášené dny).
     *
     * @return array<string,float>
     */
    public function ratesBetween(string $currency, string $from, string $to): array
    {
        return $this->history->ratesBetween($currency, $from, $to);
    }

    /**
     * Kurz ČNB k datu z uložených kurzů (víkend a svátek kryje předchozí vyhlášený den,
     * nejvýš týden zpět). Null = kurz chybí; volající nesmí pokračovat, jako by kurz byl.
     */
    public function rateOn(string $currency, string $date): ?float
    {
        return $this->history->rateOn($currency, $date);
    }
}
