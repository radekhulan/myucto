<?php

declare(strict_types=1);

/**
 * Jednoduchý migrator: spustí SQL soubory z db/migrations/ v abecedním pořadí
 * a sleduje, co už proběhlo, v tabulce `migrations`.
 *
 * Po migracích automaticky detekuje "stale" data (chybějící exchange_rate
 * nebo varsymbol) a spustí příslušné backfill skripty s --apply. Jednorázové
 * backfilly se kontrolují jen po změně migrací nebo seznamu backfillů, viz
 * runAutoBackfills(); opravné vydání bez migrací je přeskočí.
 *
 * Použití:
 *   php api/bin/migrate.php                # migrace + auto-backfill
 *   php api/bin/migrate.php --status       # jen stav, žádná akce
 *   php api/bin/migrate.php --no-backfills # migrace BEZ auto-backfillu
 *   php api/bin/migrate.php --backfills    # všechny kontroly auto-backfillu i beze změny migrací
 *   php api/bin/migrate.php --no-analyze   # bez přepočtu statistik optimizeru
 *   php api/bin/migrate.php --until=1073_x.sql # aplikovat nejvýše zadanou migraci
 *   php api/bin/migrate.php --below=1000       # jen migrace s číselnou předponou < 1000
 *   php api/bin/migrate.php --only=1000_user_suppliers.sql,1121_price_list_items.sql
 *   php api/bin/migrate.php --repair-definers          # náhled triggerů s chybějícím definerem nebo bez práv
 *   php api/bin/migrate.php --repair-definers --apply  # znovuvytvoření pod aktuálním DB účtem
 *
 * `--below` je stabilní alternativa k `--until` — neváže se na konkrétní jméno
 * souboru, které se s každou upstream migrací posouvá. `--below=1000` = přesně
 * upstreamové schéma MyInvoice (MyÚčto začíná na 1000). `--only` aplikuje jen
 * vyjmenované migrace; obojí je určené pro převod dat z MyInvoice (viz
 * manual/06_Prevod_z_MyInvoice.md), ne pro běžný provoz.
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Bank\BankApiMonthlyStatements;

$rootDir = Bootstrap::rootDir();
$config  = Config::load($rootDir);
$connection = new Connection($config);
$db      = $connection->pdo();

if (in_array('--repair-definers', $argv, true)) {
    repairMissingTriggerDefiners($db, in_array('--apply', $argv, true));
    exit(0);
}

$migrationsDir = $rootDir . '/db/migrations';
if (!is_dir($migrationsDir)) {
    fwrite(STDERR, "Migrations directory not found: {$migrationsDir}\n");
    exit(1);
}

// Zajisti tabulku migrations
$db->exec(
    'CREATE TABLE IF NOT EXISTS migrations ('
    . ' filename VARCHAR(190) PRIMARY KEY,'
    . ' applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,'
    . ' duration_ms INT UNSIGNED NOT NULL DEFAULT 0'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$applied = $db->query('SELECT filename FROM migrations')->fetchAll(\PDO::FETCH_COLUMN);
$applied = array_flip($applied);

$files = glob($migrationsDir . '/*.sql');
sort($files, SORT_STRING);

$until = null;
$below = null;
$only  = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--until=')) {
        $until = basename(substr($arg, strlen('--until=')));
    } elseif (str_starts_with($arg, '--below=')) {
        $raw = trim(substr($arg, strlen('--below=')));
        if (!ctype_digit($raw)) {
            fwrite(STDERR, "--below vyžaduje celé číslo, dostal: {$raw}\n");
            exit(2);
        }
        $below = (int) $raw;
    } elseif (str_starts_with($arg, '--only=')) {
        $list = array_values(array_filter(array_map(
            static fn (string $n): string => basename(trim($n)),
            explode(',', substr($arg, strlen('--only=')))
        )));
        if (!$list) {
            fwrite(STDERR, "--only vyžaduje aspoň jeden název migrace.\n");
            exit(2);
        }
        $only = $list;
    }
}

if ($only !== null && ($until !== null || $below !== null)) {
    fwrite(STDERR, "--only nelze kombinovat s --until ani --below.\n");
    exit(2);
}

if ($until !== null) {
    $untilIndex = array_search($until, array_map('basename', $files), true);
    if ($untilIndex === false) {
        fwrite(STDERR, "Unknown migration for --until: {$until}\n");
        exit(2);
    }
    $files = array_slice($files, 0, $untilIndex + 1);
}

if ($below !== null) {
    // Číselná předpona; připouští i písmenné vsuvky (0026a_…, 0026c_…), které
    // se do řady dostaly dodatečně. Soubor BEZ číselné předpony neumíme zařadit
    // — radši spadnout než ho tiše vynechat a postavit děravé schéma.
    $unnumbered = [];
    $selected   = [];
    foreach ($files as $f) {
        $name = basename($f);
        if (preg_match('/^(\d+)[a-z]*_/i', $name, $m) !== 1) {
            $unnumbered[] = $name;
            continue;
        }
        if ((int) $m[1] < $below) {
            $selected[] = $f;
        }
    }
    if ($unnumbered) {
        fwrite(STDERR, "--below={$below}: tyto migrace nemají číselnou předponu a nelze je zařadit:\n  "
            . implode("\n  ", $unnumbered) . "\n");
        exit(2);
    }
    if (!$selected) {
        fwrite(STDERR, "--below={$below}: žádná migrace tomu neodpovídá.\n");
        exit(2);
    }
    $files = $selected;
}

if ($only !== null) {
    $known   = array_map('basename', $files);
    $unknown = array_values(array_diff($only, $known));
    if ($unknown) {
        fwrite(STDERR, "Unknown migration for --only: " . implode(', ', $unknown) . "\n");
        exit(2);
    }
    // Pořadí drží abecedně seřazený $files, ne pořadí na příkazové řádce.
    $files = array_values(array_filter($files, static fn (string $f): bool => in_array(basename($f), $only, true)));
}

$statusOnly = in_array('--status', $argv, true);

if ($statusOnly) {
    echo "Migration status:\n";
    foreach ($files as $file) {
        $name   = basename($file);
        $marker = isset($applied[$name]) ? '[x]' : '[ ]';
        echo "  {$marker} {$name}\n";
    }
    exit(0);
}

$pending = array_filter($files, fn (string $f) => !isset($applied[basename($f)]));

if (empty($pending)) {
    echo "Žádné nové migrace k aplikaci.\n";
} else {
    echo "Pending migrations: " . count($pending) . "\n";
}

foreach ($pending as $file) {
    $name = basename($file);
    echo "  → {$name} ... ";

    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "READ FAILED\n");
        exit(1);
    }

    $start = microtime(true);
    try {
        foreach (splitSqlStatements($sql) as $stmt) {
            // Odstraň leading řádkové komentáře a prázdné řádky, abychom poznali prázdný statement
            $cleaned = preg_replace('/^(\s*--[^\n]*\n)+/', '', $stmt) ?? $stmt;
            $cleaned = trim($cleaned);
            if ($cleaned === '') {
                continue;
            }
            $db->exec($stmt);
        }
    } catch (\Throwable $e) {
        echo "FAILED\n";
        fwrite(STDERR, '  Error: ' . $e->getMessage() . "\n");
        exit(1);
    }

    $durationMs = (int) ((microtime(true) - $start) * 1000);

    // INSERT IGNORE: pokud dva migrate procesy běží paralelně (např. docker-entrypoint.sh
    // + explicitní `docker compose exec ... migrate.php`), oba mohou považovat stejný
    // soubor za pending. Migrace samotné jsou idempotentní (CREATE TABLE IF NOT EXISTS,
    // ALTER ... IF EXISTS, atd.), takže druhý běh nezmění schema. IGNORE pak zamezí
    // crash na duplicate PK v této bookkeeping tabulce.
    $stmt = $db->prepare('INSERT IGNORE INTO migrations (filename, duration_ms) VALUES (?, ?)');
    $stmt->execute([$name, $durationMs]);
    $alreadyRecorded = $stmt->rowCount() === 0;

    if ($alreadyRecorded) {
        echo "OK ({$durationMs} ms, already recorded — race with another migrator)\n";
    } else {
        echo "OK ({$durationMs} ms)\n";
    }
}

echo "Hotovo.\n";

// Auditní historie deníku (§ 12 ZoÚ) — po importu dumpu tabulky deníku ztratí
// SYSTEM VERSIONING a migrace 1029/1167 se už nespustí. Kontrola běží po každém
// migrate.php, i bez pending migrací. Selhání deploy nezastaví, jen hlasitě varuje;
// chybějící versioning hlásí i Diagnostika (check-schema) a invariant I29.
try {
    foreach ((new \MyInvoice\Service\System\Schema\JournalVersioningSelfHeal($db))->heal() as $table) {
        echo "Samooprava: tabulka {$table} znovu dostala SYSTEM VERSIONING (auditní historie deníku).\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'VAROVÁNÍ: deníku se nepodařilo doplnit SYSTEM VERSIONING: ' . $e->getMessage() . "\n");
}

// Zahoď sdílenou cache introspekce schématu (hasTable/hasColumn). Ta drží odpovědi
// mezi requesty a migrace je právě mohla změnit — bez invalidace by aplikace až do
// vypršení TTL tvrdila, že nový sloupec neexistuje, a tiše by běžela bez feature,
// kterou migrace přinesla. Provádí se i když nebyly žádné pending migrace: cesta je
// levná a stav po `migrate.php` má být vždy konzistentní.
$connection->invalidateSchemaCache();

// Assety frontendu z předchozích vydání. Nasazení rozbalí bundle přes starý strom
// a migrate.php je jediný krok, který proběhne po každém nasazení. Selhání deploy nezastaví.
try {
    $pruned = \MyInvoice\Service\Update\FrontendAssetPruner::forInstallation()->prune();
    if ($pruned['removed'] > 0) {
        echo 'Smazáno ' . $pruned['removed'] . ' starých souborů frontendu (' . round($pruned['bytes'] / 1048576, 1) . " MB).\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'VAROVÁNÍ: úklid starých souborů frontendu selhal: ' . $e->getMessage() . "\n");
}

// Statistiky optimizeru účetních tabulek. Importéry si je přepočítají samy (TableStatistics),
// ale ruční obnova dumpu nebo přenos instance je obejde a optimizer pak volí plné průchody:
// na produkci po přenosu dat seznam přijatých faktur 1,4 s místo 5 ms. Na 240 MB DB trvá < 1 s.
if (!in_array('--no-analyze', $argv, true)) {
    $analyzeStart = microtime(true);
    \MyInvoice\Infrastructure\Database\TableStatistics::analyze($db, \MyInvoice\Infrastructure\Database\TableStatistics::IMPORTED_ACCOUNTING_TABLES);
    echo 'Statistiky optimizeru přepočítány (' . (int) round((microtime(true) - $analyzeStart) * 1000) . " ms).\n";
}

// Auto-backfill po migracích — detekuje stale data a spouští příslušné skripty
// s --apply. Skip pokud user dal --no-backfills (CI / read-only deploy).
if (!in_array('--no-backfills', $argv, true)) {
    runAutoBackfills($db, __DIR__, $connection, in_array('--backfills', $argv, true));
}

/**
 * Detekuje 2 kategorie chybějících dat a spouští odpovídající backfill skripty.
 * Idempotentní: prázdné COUNT → skip skript. Výstup skriptu se streamuje na
 * stdout/stderr (passthru), aby uživatel viděl pokrok per řádek.
 */
function runAutoBackfills(\PDO $db, string $binDir, Connection $connection, bool $force = false): void
{
    $checks = [
        [
            'name' => 'bank-api-months',
            'reason' => 'bankovních výpisů k měsíčnímu seskupení API účtů',
            'count' => static fn (): int => (int) array_sum(array_column((new BankApiMonthlyStatements($db))->pendingBackfillAccounts(), 'statement_count')),
            'script' => 'backfill-bank-api-months.php',
        ],
        [
            'name'    => 'exchange-rates',
            // #238: počítej OBĚ strany — přijaté i VYSTAVENÉ faktury. Skript
            // backfill-exchange-rates.php řeší obojí, ale pokud žádná přijatá kurz
            // nepostrádala, dřív se vůbec nespustil, i když vystavené kurz neměly.
            'reason'  => 'non-CZK faktury (přijaté i vystavené) bez exchange_rate',
            'count'   => "SELECT
                            (SELECT COUNT(*) FROM purchase_invoices pi
                                JOIN currencies cur ON cur.id = pi.currency_id
                               WHERE pi.exchange_rate IS NULL
                                 AND cur.code != 'CZK'
                                 AND pi.status != 'cancelled')
                          + (SELECT COUNT(*) FROM invoices i
                                JOIN currencies cur ON cur.id = i.currency_id
                               WHERE i.exchange_rate IS NULL
                                 AND cur.code != 'CZK'
                                 AND i.status NOT IN ('cancelled', 'draft'))",
            'script'  => 'backfill-exchange-rates.php',
        ],
        [
            'name'    => 'purchase-varsymbols',
            'reason'  => 'přijaté faktury bez varsymbolu',
            'count'   => "SELECT COUNT(*) FROM purchase_invoices
                           WHERE varsymbol IS NULL
                             AND status != 'cancelled'",
            'script'  => 'backfill-purchase-varsymbols.php',
        ],
        [
            // Číselník sazeb členských států je seed migrací 1152/1292/1294, takže po
            // ztrátě obsahu ho migrate.php sám nevrátí — migrace jsou evidované jako
            // proběhlé. Přitom právě „spusťte php api/bin/migrate.php" radí uživateli
            // KAŽDÁ hláška, která na prázdný číselník narazí (import i vystavení
            // odmítne doklad se sazbou vyšší než 0 %). Bez tohohle kroku ta rada lže.
            //
            // Podmínka se ptá na SEEDOVANÉ řádky, ne na prázdnou tabulku: instalace,
            // kde si někdo po ztrátě založil vlastní sazbu (`is_custom = 1`), by jinak
            // vypadala zdravě a seed by se nedotáhl.
            'name'    => 'oss-member-state-rates',
            'always'  => true,
            'reason'  => 'chybějící legislativní číselník sazeb členských států',
            'count'   => "SELECT CASE WHEN EXISTS (
                              SELECT 1 FROM oss_member_state_rates WHERE is_custom = 0
                          ) THEN 0 ELSE 1 END",
            'script'  => 'backfill-oss-rates.php',
        ],
        [
            // Ostatní globální seedy z migrací (svátky, katalog klíčových slov nákladů,
            // příjemci podání, značky převodů) — stejný důvod jako u sazeb výše.
            // Náhled běží v transakci, která se vždy vrátí, viz GlobalSeedRestorer.
            'name'    => 'global-seeds',
            'always'  => true,
            'reason'  => 'chybějících řádků globálních číselníků',
            'count'   => static fn (): int => (int) array_sum(
                (new \MyInvoice\Service\System\GlobalSeedRestorer($db, \MyInvoice\Bootstrap::rootDir() . '/db/migrations'))->pending()
            ),
            'script'  => 'restore-global-seeds.php',
        ],
        [
            // Koncovka karty u pohybů importovaných před migrací 1799 — rozhoduje PHP
            // (CardNumberMask), ne SQL, viz CardLast4Backfill.
            'name'    => 'card-last4-fio',
            'reason'  => 'bankovních pohybů s rozpoznanou kartou bez uložené koncovky',
            'count'   => static fn (): int => (new \MyInvoice\Service\Bank\Card\CardLast4Backfill($db))->pending(),
            'script'  => 'backfill-card-last4.php',
        ],
        [
            // Původní částka platby v cizí měně, kterou banka uvedla jen v textu pohybu
            // (karta ČS, Fio). Rozhoduje PHP (OriginalAmountText), viz OriginalAmountBackfill.
            'name'    => 'original-amount',
            'reason'  => 'bankovních pohybů s částkou v cizí měně jen v textu',
            'count'   => static fn (): int => (new \MyInvoice\Service\Bank\OriginalAmountBackfill($db))->pending(),
            'script'  => 'backfill-original-amount.php',
        ],
        [
            // Rodná čísla dětí a manžela/manželky v daňovém profilu uložená otevřeně
            // před migrací 2160 (H28). Šifruje PHP, viz TaxFamilyBirthNumberBackfill.
            'name'    => 'tax-family-birth-numbers',
            'reason'  => 'otevřeně uložených rodných čísel v daňovém profilu',
            'count'   => static fn (): int => \MyInvoice\Service\Tax\TaxFamilyBirthNumberBackfill::pendingIn($db),
            'script'  => 'backfill-tax-family-birth-numbers.php',
        ],
        [
            // Originály příchozích dokladů uložené do kořene Dokumentů před zavedením
            // složky „Příchozí doklady / rok / měsíc", viz SubmissionFolderBackfill.
            'name'    => 'submission-folders',
            'reason'  => 'příchozích dokladů v kořeni Dokumentů',
            'count'   => static fn (): int => (new \MyInvoice\Service\PurchaseInvoice\SubmissionFolderBackfill($db))->pending(),
            'script'  => 'backfill-submission-folders.php',
        ],
        [
            // Převod stávajících číselných řad do číselníku (migrace 2268), viz NumberSeriesCatalog.
            'name'    => 'number-series-convert',
            'reason'  => 'firem bez převedených číselných řad v číselníku',
            'count'   => static fn (): int => (new \MyInvoice\Service\NumberSeries\NumberSeriesCatalog(
                $connection,
                new \MyInvoice\Repository\NumberSeriesRepository($connection),
            ))->pending(),
            'script'  => 'number-series-convert.php',
        ],
        [
            // Bankovní zápisy v otevřených obdobích s číslem mimo řadu účtu (migrace 1896),
            // viz BankDocumentNumberBackfill.
            'name'    => 'bank-document-series',
            'reason'  => 'bankovních zápisů k přečíslování na dokladovou řadu účtu',
            'count'   => static fn (): int => (new \MyInvoice\Service\Accounting\Bank\BankDocumentNumberBackfill($connection))->pending(),
            'script'  => 'bank-document-series-backfill.php',
        ],
        [
            // Zápisy faktur z automatického zaúčtování a přeúčtování bez čísla dokladu
            // (jen otevřená období), viz DocumentEntryNumberBackfill.
            'name'    => 'document-entry-number',
            'reason'  => 'zápisů faktur bez čísla dokladu',
            'count'   => static fn (): int => (new \MyInvoice\Service\Accounting\DocumentEntryNumberBackfill($connection))->pending(),
            'script'  => 'document-entry-number-backfill.php',
        ],
        [
            // Zaúčtované úhrady přijatých faktur s haléřovým zbytkem na 321 (doklad se
            // zaokrouhlením, dobropis s vratkou), jen otevřená období, přepis na místě.
            // Viz PurchaseRoundingSettlementBackfill.
            'name'    => 'purchase-rounding-settlement',
            'reason'  => 'úhrad přijatých faktur k dorovnání haléřového zbytku',
            // Náhled běží přes engine účtování (dry-run v transakci), takže služba i její
            // závislosti musí sdílet JEDNO spojení z kontejneru — s vlastním spojením by
            // rollback náhledu nezahrnul zápisy enginu.
            'count'   => static fn (): int => \MyInvoice\Bootstrap::buildApp()->getContainer()
                ->get(\MyInvoice\Service\Accounting\Bank\PurchaseRoundingSettlementBackfill::class)
                ->pending(),
            'script'  => 'purchase-rounding-settlement-backfill.php',
        ],
        [
            // Konečné přijaté faktury propojené se zálohou dřív, než se záloha spárovala
            // s platbou: odečítají nulovou zálohu (issue #313), viz LinkedAdvanceAmount.
            'name'    => 'linked-advance-amount',
            'reason'  => 'konečných faktur s chybějící uhrazenou zálohou',
            'count'   => static fn (): int => (new \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount($connection))->pending(),
            'script'  => 'backfill-linked-advance-amount.php',
        ],
        [
            // Převzaté faktury s částkou už po odpočtu zálohy, kterým ji úhrada spárovaná
            // po převodu odečetla podruhé, viz TakenOverAdvanceRepair.
            'name'    => 'taken-over-advance-amount',
            'reason'  => 'převzatých faktur se zálohou odečtenou podruhé',
            'count'   => static fn (): int => \MyInvoice\Bootstrap::buildApp()->getContainer()
                ->get(\MyInvoice\Service\PurchaseInvoice\TakenOverAdvanceRepair::class)
                ->pending(),
            'script'  => 'backfill-linked-advance-amount.php',
            'args'    => ['--taken-over'],
        ],
        [
            // Zápisy plateb z devizového účtu bez částky v cizí měně na bankovní straně: uzávěrka
            // pak účet nenabídne k přecenění, viz BankForeignTraceBackfill.
            'name'    => 'bank-foreign-trace',
            'reason'  => 'bankovních zápisů bez částky v cizí měně',
            'count'   => static fn (): int => (new \MyInvoice\Service\Accounting\Bank\BankForeignTraceBackfill($db))->pending(),
            'script'  => 'backfill-bank-foreign-trace.php',
        ],
        [
            // Úhrady ostatních položek se splátkami přiřazené před migrací 2237 bez vazby
            // na splátku, viz OtherItemInstallmentBackfill.
            'name'    => 'other-item-installments',
            'reason'  => 'úhrad ostatních položek bez splátky',
            'count'   => static fn (): int => (new \MyInvoice\Service\Accounting\OtherItemInstallmentBackfill($db))->pending(),
            'script'  => 'backfill-other-item-installments.php',
        ],
        [
            // Kurzy ČNB aktuálního a předchozího roku u měn, které instance používá: denní
            // cron je doplňuje jen 30 dní zpět od zřízení instance. Krok běží i po aktualizaci
            // (nativní update i start Docker kontejneru volají migrate.php), stahuje roční
            // soubory ČNB a končí vždy kódem 0, výpadek sítě migraci nezastaví.
            // Viz CnbRateGapFiller.
            'name'    => 'cnb-rate-history',
            'reason'  => 'pracovních dnů bez kurzu ČNB za aktuální a předchozí rok',
            'count'   => static fn (): int => \MyInvoice\Service\Currency\CnbRateGapFiller::missingDayCount(
                \MyInvoice\Bootstrap::buildApp()->getContainer()
                    ->get(\MyInvoice\Service\Currency\CnbRateGapFiller::class)
                    ->coverage()
            ),
            'script'  => 'backfill-cnb-rates.php',
            'args'    => ['--gaps'],
        ],
    ];

    echo "\n=== Auto-backfill check ===\n";

    // Jednorázové backfilly dohánějí data k určité migraci nebo opravě kódu. Kontrola
    // stojí na velké DB sekundy a nedokončitelný zbytek by skript pouštěl při každém
    // nasazení i startu kontejneru. Proto běží, jen když se od posledního úspěšného
    // běhu změnila poslední migrace nebo seznam backfillů (opravné vydání bez migrací
    // je přeskočí). Samoopravy číselníků ('always') běží vždy: po obnově dumpu na ně
    // odkazují chybové hlášky, a `--backfills` vynutí všechny kontroly.
    $fingerprint = autoBackfillFingerprint($db, $checks);
    $stored = null;
    try {
        $stmt = $db->prepare('SELECT v FROM app_meta WHERE k = ?');
        $stmt->execute(['auto_backfill_fingerprint']);
        $stored = $stmt->fetchColumn();
    } catch (\Throwable) {
    }
    $runOneOff = $force || $stored !== $fingerprint;
    if (!$runOneOff) {
        echo "  Migrace ani seznam backfillů se od posledního běhu nezměnily, jednorázové backfilly přeskočeny (vynutí --backfills).\n";
    }

    $ranAny = false;
    $clean = true;
    foreach ($checks as $c) {
        if (!$runOneOff && empty($c['always'])) {
            continue;
        }
        try {
            $count = is_callable($c['count']) ? $c['count']() : (int) $db->query($c['count'])->fetchColumn();
        } catch (\Throwable $e) {
            // Tabulka může chybět na čerstvé instalaci před prvními migracemi —
            // tolerance: skip, neházet fatal.
            echo "  [{$c['name']}] skip (DB query failed: " . $e->getMessage() . ")\n";
            $clean = false;
            continue;
        }
        if ($count === 0) {
            echo "  [{$c['name']}] OK — žádná stale data\n";
            continue;
        }
        $ranAny = true;
        echo "\n→ [{$c['name']}] nalezeno {$count} {$c['reason']}, spouštím {$c['script']} --apply\n";
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binDir . '/' . $c['script'])
            . implode('', array_map(static fn (string $a): string => ' ' . escapeshellarg($a), $c['args'] ?? [])) . ' --apply';
        passthru($cmd, $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, "  ✗ {$c['script']} skončil s exit code {$exitCode}\n");
            $clean = false;
        }
    }
    if (!$ranAny) {
        echo "Vše OK, žádný backfill nepotřeba.\n";
    }
    // Otisk se zapíše jen po úplném běhu bez chyby, jinak se kontroly zopakují příště.
    if ($runOneOff && $clean) {
        try {
            $db->prepare('INSERT INTO app_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
                ->execute(['auto_backfill_fingerprint', $fingerprint]);
        } catch (\Throwable $e) {
            fwrite(STDERR, '  VAROVÁNÍ: stav auto-backfillu se nepodařilo uložit: ' . $e->getMessage() . "\n");
        }
    }
}

/**
 * Otisk stavu, při kterém jednorázové backfilly naposledy proběhly: poslední
 * aplikovaná migrace a názvy kontrol. Nová migrace i nově přidaný backfill otisk změní.
 *
 * @param list<array<string,mixed>> $checks
 */
function autoBackfillFingerprint(\PDO $db, array $checks): string
{
    $last = (string) $db->query("SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(filename), '')) FROM migrations")->fetchColumn();
    $names = array_map(static fn (array $c): string => (string) $c['name'], $checks);
    sort($names, SORT_STRING);
    return $last . '|' . sha1(implode(',', $names));
}

/**
 * Rozdělí SQL na jednotlivé statementy podle aktuálního delimiteru.
 * Default delimiter `;` lze přepnout direktivou `DELIMITER xxx` (klient-side, na vlastním řádku),
 * což je nutné pro CREATE PROCEDURE / TRIGGER s `;` uvnitř těla.
 *
 * Respektuje single-quoted stringy a komentáře `-- ...` a `/* ... *\/`.
 */
function splitSqlStatements(string $sql): array
{
    return \MyInvoice\Infrastructure\Database\SqlStatementSplitter::split($sql);
}

/**
 * Opraví triggery přenesené dumpem z jiného serveru, jejichž DEFINER v cílové
 * MariaDB neexistuje, nebo existuje, ale k této databázi nemá práva (výpočet
 * pak padá chybou 1142). Bez --apply pouze vypíše rozsah a obě možnosti opravy.
 * Při aplikaci zachová tělo triggeru i jeho SQL mode a změní jen vlastníka na
 * CURRENT_USER ({@see \MyInvoice\Infrastructure\Database\TriggerDefinerRepair}).
 */
function repairMissingTriggerDefiners(\PDO $db, bool $apply): void
{
    $repair = new \MyInvoice\Infrastructure\Database\TriggerDefinerRepair($db);
    $state = $repair->inspect();
    $database = $state['database'];
    $broken = $state['triggers'];
    $missing = array_values(array_filter(
        $broken,
        static fn (array $row): bool => $row['problem'] === \MyInvoice\Infrastructure\Database\TriggerDefinerRepair::PROBLEM_MISSING,
    ));

    echo sprintf(
        "Databáze: %s, aktuální účet: %s, triggery s chybějícím definerem: %d, s definerem bez práv k databázi: %d\n",
        $database,
        $state['current_user'],
        count($missing),
        count($broken) - count($missing),
    );
    if ($broken === []) {
        echo "Není co opravovat.\n";
        return;
    }
    if (!$apply) {
        $byDefiner = [];
        foreach ($broken as $row) {
            $key = $row['definer'] . "\0" . $row['problem'];
            $byDefiner[$key] = ($byDefiner[$key] ?? 0) + 1;
        }
        $grants = [];
        foreach ($byDefiner as $key => $count) {
            [$definer, $problem] = explode("\0", $key, 2);
            if ($problem === \MyInvoice\Infrastructure\Database\TriggerDefinerRepair::PROBLEM_MISSING) {
                echo "  {$definer}: {$count} (účet na serveru neexistuje)\n";
            } else {
                echo "  {$definer}: {$count} (účet existuje, ale nemá k databázi {$database} práva "
                    . implode(', ', \MyInvoice\Infrastructure\Database\TriggerDefinerRepair::REQUIRED_PRIVILEGES)
                    . "; zápis pak končí chybou 1142)\n";
                $grants[] = \MyInvoice\Infrastructure\Database\TriggerDefinerRepair::grantStatement($definer, $database);
            }
        }
        echo "Náhled bez změn. Pro opravu přidej --apply: triggery se znovu vytvoří pod aktuálním účtem.\n";
        if ($grants !== []) {
            echo "Účtu, který existuje, může místo toho správce databáze přidělit práva:\n";
            foreach ($grants as $grant) {
                echo "  {$grant}\n";
            }
        }
        return;
    }

    $repaired = $repair->repair($broken);
    echo "Opraveno triggerů: {$repaired}.\n";
}
