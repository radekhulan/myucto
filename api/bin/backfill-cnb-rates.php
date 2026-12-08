<?php

declare(strict_types=1);

/**
 * Backfill historických denních kurzů ČNB do `exchange_rates`.
 *
 * Proč: tabulka se dosud plnila jen jako ad-hoc cache při prvním dotazu na konkrétní den
 * ({@see \MyInvoice\Service\Currency\CnbExchangeRateClient}), takže historie byla děravá. Účtování
 * cizoměnového dokladu pak spadlo na `last_known` fallback (kurz z jiného dne) a kurz zadaný
 * na faktuře nebylo proti čemu validovat. Načtením souvislé historie odpadnou živá HTTP volání
 * na ČNB při dávkovém účtování i kontrola kurzu proti prázdné tabulce.
 *
 * Zdroj: roční textový export ČNB (jeden request na rok místo jednoho na den):
 *   https://www.cnb.cz/cs/financni-trhy/devizovy-trh/kurzy-devizoveho-trhu/kurzy-devizoveho-trhu/rok.txt?rok=YYYY
 * Formát: hlavička `Datum|1 AUD|...|100 JPY|...`, řádky `02.01.2024|15,278|...`.
 * Desetinná čárka, hodnota platí pro NÁSOBITELE z hlavičky (100 JPY) — do DB se ukládá kurz
 * na 1 jednotku (JPY 13,108/100 = 0,131080), shodně s CnbExchangeRateClient.
 *
 * ČNB vyhlašuje kurz jen v pracovní dny; víkendy/svátky se nedoplňují (konzumenti mají
 * last_known fallback a §4 ZoÚ stejně velí kurz vyhlášený k rozhodnému dni).
 *
 * Idempotentní: INSERT ... ON DUPLICATE KEY UPDATE, druhý běh nic neduplikuje.
 * Logiku stažení, parsování a zápisu nese {@see \MyInvoice\Service\Currency\CnbRateHistory}.
 *
 * Použití:
 *   php api/bin/backfill-cnb-rates.php --from=2024 --to=2026           # dry-run
 *   php api/bin/backfill-cnb-rates.php --from=2024 --to=2026 --apply   # zápis
 *   php api/bin/backfill-cnb-rates.php --from=2024 --to=2026 --apply --currency=EUR
 *   php api/bin/backfill-cnb-rates.php --gaps            # náhled mezer aktuálního a předchozího roku
 *   php api/bin/backfill-cnb-rates.php --gaps --apply    # jejich doplnění
 *
 * `--gaps` je krok po migracích a aktualizaci (spouští ho auto-backfill v `migrate.php`):
 * doplní jen chybějící kurzy měn, které instance používá, za aktuální a předchozí rok
 * ({@see \MyInvoice\Service\Currency\CnbRateGapFiller}), uložené kurzy nepřepisuje.
 * Končí vždy kódem 0: výpadek ČNB ani jiná chyba nesmí zastavit aktualizaci, jen se vypíše.
 */

require __DIR__ . '/../vendor/autoload.php';

// Zóna se musí nastavit DŘÍV, než se sáhne na date() při výchozích hodnotách
// argumentů — Config::load() ji nastavuje sám, ale ten se tu volá až později.
// Bez toho by na instalaci s prázdným `date.timezone` (spravovaný hosting = UTC)
// mezi půlnocí a druhou hodinou 1. ledna platil ještě starý rok a skript by nový
// rok odmítl jako mimo rozsah.
\MyInvoice\Infrastructure\Config\Config::load(\MyInvoice\Bootstrap::rootDir());

function argValue(array $argv, string $key): ?string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, "--{$key}=")) {
            return substr($arg, strlen($key) + 3);
        }
    }
    return null;
}

$dryRun   = !in_array('--apply', $argv, true);

if (in_array('--gaps', $argv, true)) {
    try {
        $filler = \MyInvoice\Bootstrap::buildApp()->getContainer()
            ->get(\MyInvoice\Service\Currency\CnbRateGapFiller::class);
        $result = $filler->fill(apply: !$dryRun);
    } catch (\Throwable $e) {
        $result = ['error' => $e->getMessage()];
    }
    if (($result['error'] ?? null) !== null) {
        fwrite(STDERR, '  Kurzy ČNB: doplnění mezer selhalo (' . $result['error'] . "), doplní je noční cron-cnb-rates.\n");
        exit(0);
    }
    printf(
        "%sKurzy ČNB od %s (%s): %d prac. dnů bez kurzu, %d doplněno, %d chybí.\n",
        $dryRun ? '[DRY-RUN] ' : '',
        $result['from'],
        $result['currencies'] === [] ? 'bez cizích měn' : implode(', ', $result['currencies']),
        $result['gap_days'],
        $result['fetched_days'],
        $result['missing_days'],
    );
    if ($result['failed_years'] !== []) {
        fwrite(STDERR, '  Stažení ročního souboru ČNB selhalo (' . implode(', ', $result['failed_years'])
            . "), doplní je noční cron-cnb-rates.\n");
    }
    exit(0);
}
$fromYear = (int) (argValue($argv, 'from') ?? date('Y'));
$toYear   = (int) (argValue($argv, 'to') ?? date('Y'));
$only     = argValue($argv, 'currency');
$only     = $only !== null ? strtoupper($only) : null;

if ($fromYear < 1991 || $toYear < $fromYear || $toYear > (int) date('Y')) {
    fwrite(STDERR, "Neplatný rozsah let (ČNB vyhlašuje kurzy od 1991).\n");
    exit(2);
}

$history = \MyInvoice\Bootstrap::buildApp()->getContainer()
    ->get(\MyInvoice\Service\Currency\CnbRateHistory::class);

$prefix = $dryRun ? '[DRY-RUN] ' : '';
echo "{$prefix}Backfill kurzů ČNB — roky {$fromYear}–{$toYear}"
    . ($only !== null ? ", jen {$only}" : '') . ".\n";

$totalRows = 0;
$totalDays = 0;

for ($year = $fromYear; $year <= $toYear; $year++) {
    // Stažení, parsování i zápis drží CnbRateHistory (sdílí je příprava kurzů převodů,
    // cron a aktualizace); skript jen vypisuje výsledek.
    $result = $history->backfillYear($year, $only, !$dryRun);
    if ($result['status'] === 'failed') {
        fwrite(STDERR, "  {$year}: stažení selhalo, přeskakuji.\n");
        continue;
    }
    if ($result['status'] === 'bad_header') {
        fwrite(STDERR, "  {$year}: neočekávaný formát hlavičky, přeskakuji.\n");
        continue;
    }
    if ($result['status'] === 'no_currency') {
        fwrite(STDERR, "  {$year}: v hlavičce nenalezena žádná měna, přeskakuji.\n");
        continue;
    }

    printf("  %d: %3d dnů, %5d kurzů%s\n", $year, $result['days'], $result['rows'], $dryRun ? ' (neuloženo)' : '');
    $totalRows += $result['rows'];
    $totalDays += $result['days'];
}

echo "───────────────────────────────────────────────\n";
printf("  celkem: %d dnů, %d kurzů\n", $totalDays, $totalRows);
if ($dryRun) {
    echo "\n(dry-run — nic nebylo zapsáno; pro ostrý běh přidej --apply)\n";
}
