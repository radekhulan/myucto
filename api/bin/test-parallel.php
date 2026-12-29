<?php

declare(strict_types=1);

use MyInvoice\Infrastructure\Database\TriggerMetadata;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Spustí testy paralelně, ale nikdy nad jednou databází.
 *
 * Pro každý ParaTest worker vytvoří klon již připravené `*_test` databáze.
 * Nepouští migrace ani seed čtyřikrát: kopíruje hotové DDL, data, triggery,
 * views a uložené rutiny. HTTP testy zůstávají sériové nad zdrojovou test DB,
 * protože jejich server musí číst tutéž databázi jako PHPUnit proces.
 *
 * Použití:
 *   php api/bin/test-parallel.php
 *   php api/bin/test-parallel.php --processes=4 --application
 *   php api/bin/test-parallel.php --source=myucto_test --keep-databases
 */

/** @return never */
function fail(string $message): never
{
    fwrite(STDERR, "[PARALLEL TEST] {$message}\n");
    exit(2);
}

function quoteIdentifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function assertTestDatabaseName(string $database, string $label): void
{
    if (preg_match('/^[A-Za-z0-9_]+$/D', $database) !== 1 || !str_ends_with($database, '_test')) {
        fail("{$label} musí být bezpečný název databáze končící _test.");
    }
}

/** @return array<string,mixed> */
function sourceConfig(string $rootDir): array
{
    $path = $rootDir . '/cfg.php';
    if (!is_file($path)) {
        fail('cfg.php chybí; pro izolované integrační testy není znám zdroj DB.');
    }
    $config = require $path;
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        fail('cfg.php neobsahuje konfiguraci db.');
    }

    return $config;
}

/** @return list<string> */
function databaseObjects(PDO $pdo, string $schema, string $type): array
{
    $sql = $type === 'VIEW'
        ? 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'VIEW\' ORDER BY TABLE_NAME'
        : 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE <> \'VIEW\' ORDER BY TABLE_NAME';
    $statement = $pdo->prepare($sql);
    $statement->execute([$schema]);

    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * @param list<string> $tables
 * @return list<string>
 */
function tablesInForeignKeyOrder(PDO $pdo, string $schema, array $tables): array
{
    $known = array_fill_keys($tables, true);
    $dependencies = array_fill_keys($tables, []);
    $statement = $pdo->prepare(
        'SELECT TABLE_NAME, REFERENCED_TABLE_NAME
           FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
    );
    $statement->execute([$schema]);
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $table = (string) $row['TABLE_NAME'];
        $parent = (string) $row['REFERENCED_TABLE_NAME'];
        if (isset($known[$table]) && isset($known[$parent]) && $table !== $parent) {
            $dependencies[$table][$parent] = true;
        }
    }

    $pending = array_fill_keys($tables, true);
    $ordered = [];
    while ($pending !== []) {
        $ready = [];
        foreach (array_keys($pending) as $table) {
            if (array_intersect_key($dependencies[$table], $pending) === []) {
                $ready[] = $table;
            }
        }
        if ($ready === []) {
            $ready = array_keys($pending);
        }
        sort($ready);
        foreach ($ready as $table) {
            unset($pending[$table]);
            $ordered[] = $table;
        }
    }

    return $ordered;
}

function showCreate(PDO $pdo, string $kind, string $schema, string $name): string
{
    $statement = $pdo->query('SHOW CREATE ' . $kind . ' ' . quoteIdentifier($schema) . '.' . quoteIdentifier($name));
    $row = $statement?->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        throw new RuntimeException("Nelze načíst DDL {$kind} {$name}.");
    }
    foreach ($row as $key => $value) {
        if (str_starts_with(strtolower((string) $key), 'create ') || $key === 'SQL Original Statement') {
            return (string) $value;
        }
    }

    throw new RuntimeException("SHOW CREATE {$kind} {$name} nevrátilo DDL.");
}

function sourceClonePlan(PDO $pdo, string $source): array
{
    assertTestDatabaseName($source, 'Zdroj');
    $tables = tablesInForeignKeyOrder($pdo, $source, databaseObjects($pdo, $source, 'BASE TABLE'));
    if ($tables === []) {
        throw new RuntimeException('Zdrojová testovací databáze nemá tabulky.');
    }
    $plan = ['source' => $source, 'tables' => [], 'views' => [], 'triggers' => [], 'routines' => []];
    $statement = $pdo->prepare(
        "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND UPPER(EXTRA) NOT LIKE '%GENERATED%'
         ORDER BY TABLE_NAME, ORDINAL_POSITION",
    );
    $statement->execute([$source]);
    $columns = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['TABLE_NAME']][] = (string) $row['COLUMN_NAME'];
    }
    foreach ($tables as $table) {
        if (empty($columns[$table])) {
            throw new RuntimeException("Tabulka {$table} neobsahuje kopírovatelné sloupce.");
        }
        $plan['tables'][$table] = [
            'ddl' => showCreate($pdo, 'TABLE', $source, $table),
            'columns' => implode(', ', array_map(quoteIdentifier(...), $columns[$table])),
            'has_rows' => $pdo->query(
                'SELECT 1 FROM ' . quoteIdentifier($source) . '.' . quoteIdentifier($table) . ' LIMIT 1',
            )->fetchColumn() !== false,
        ];
    }
    foreach (databaseObjects($pdo, $source, 'VIEW') as $view) {
        $plan['views'][] = showCreate($pdo, 'VIEW', $source, $view);
    }
    foreach (TriggerMetadata::read($pdo, $source) as $trigger) {
        $plan['triggers'][] = [
            'table' => (string) $trigger['EVENT_OBJECT_TABLE'],
            'ddl' => showCreate($pdo, 'TRIGGER', $source, (string) $trigger['TRIGGER_NAME']),
        ];
    }
    $statement = $pdo->prepare(
        'SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_TYPE, ROUTINE_NAME',
    );
    $statement->execute([$source]);
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $routine) {
        $plan['routines'][] = showCreate($pdo, (string) $routine['ROUTINE_TYPE'], $source, (string) $routine['ROUTINE_NAME']);
    }
    return $plan;
}

function cloneDatabase(PDO $pdo, array $plan, string $target): void
{
    $source = $plan['source'];
    assertTestDatabaseName($source, 'Zdroj');
    assertTestDatabaseName($target, 'Cíl');
    if ($source === $target) {
        throw new RuntimeException('Zdroj a cíl klonu musí být odlišné.');
    }
    $pdo->exec('DROP DATABASE IF EXISTS ' . quoteIdentifier($target));
    $pdo->exec('CREATE DATABASE ' . quoteIdentifier($target) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    try {
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('USE ' . quoteIdentifier($target));
        foreach ($plan['tables'] as $name => $table) {
            try {
                $pdo->exec($table['ddl']);
            } catch (Throwable $e) {
                throw new RuntimeException("DDL tabulky {$name} nelze zkopírovat.", previous: $e);
            }
        }
        $targetTables = array_fill_keys(databaseObjects($pdo, $target, 'BASE TABLE'), true);
        $missingTables = array_diff_key($plan['tables'], $targetTables);
        if ($missingTables !== []) {
            throw new RuntimeException('Po kopii DDL chybí tabulky: ' . implode(', ', array_keys($missingTables)));
        }
        foreach ($plan['tables'] as $name => $table) {
            if (!$table['has_rows']) {
                continue;
            }
            try {
                $pdo->exec(
                'INSERT INTO ' . quoteIdentifier($target) . '.' . quoteIdentifier($name) . ' (' . $table['columns'] . ')'
                . ' SELECT ' . $table['columns'] . ' FROM ' . quoteIdentifier($source) . '.' . quoteIdentifier($name),
                );
            } catch (Throwable $e) {
                throw new RuntimeException("Data tabulky {$name} nelze zkopírovat.", previous: $e);
            }
        }
        foreach ($plan['views'] as $ddl) {
            $pdo->exec($ddl);
        }
        foreach ($plan['triggers'] as $trigger) {
            if (!isset($targetTables[$trigger['table']])) {
                throw new RuntimeException('Trigger míří na chybějící tabulku.');
            }
            $pdo->exec($trigger['ddl']);
        }
        foreach ($plan['routines'] as $ddl) {
            $pdo->exec($ddl);
        }
    } catch (Throwable $e) {
        \MyInvoice\Service\Anonymization\DatabaseCloner::dropDatabase($pdo, $target);
        throw $e;
    } finally {
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }
}

function runProcess(array $command, string $cwd, array $environment): int
{
    $process = new Process($command, $cwd, $environment);
    $process->setTimeout(null);
    $process->run(static function (string $type, string $output): void {
        $stream = $type === Process::ERR ? STDERR : STDOUT;
        fwrite($stream, $output);
    });

    return $process->getExitCode() ?? 1;
}

function reportOutputPath(mixed $path, string $invocationDirectory, string $option): string
{
    if (!is_string($path) || trim($path) === '' || str_contains($path, "\0") || str_ends_with($path, '/') || str_ends_with($path, '\\')) {
        throw new InvalidArgumentException("{$option} vyžaduje cestu k souboru.");
    }
    $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\')
        || preg_match('~^[A-Za-z]:[/\\\\]~', $path) === 1;
    if (!$absolute && str_contains($path, ':')) {
        throw new InvalidArgumentException("{$option} vyžaduje relativní nebo absolutní cestu k souboru.");
    }
    if (!$absolute) {
        $path = $invocationDirectory . DIRECTORY_SEPARATOR . $path;
    }
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Nelze vytvořit adresář reportu.');
    }
    $directory = realpath($directory);
    if ($directory === false || !is_writable($directory)) {
        throw new RuntimeException('Adresář reportu není zapisovatelný.');
    }
    $file = $directory . DIRECTORY_SEPARATOR . basename($path);
    if (is_dir($file) || (file_exists($file) && !is_writable($file))) {
        throw new RuntimeException('Cíl reportu není zapisovatelný soubor.');
    }
    return $file;
}

function junitLogPaths(mixed $path, string $invocationDirectory): array
{
    $parallel = reportOutputPath($path, $invocationDirectory, '--log-junit');
    $http = preg_match('/\.xml$/i', $parallel) === 1
        ? substr($parallel, 0, -4) . '.http.xml'
        : $parallel . '.http.xml';
    $http = reportOutputPath($http, $invocationDirectory, '--log-junit');
    $rerun = preg_match('/\.xml$/i', $parallel) === 1 ? substr($parallel, 0, -4) . '.rerun.xml' : $parallel . '.rerun.xml';
    return ['parallel' => $parallel, 'http' => $http, 'rerun' => $rerun];
}

/**
 * Otisk stavu kódu: HEAD + necommitnuté změny + obsah nesledovaných souborů. Stejný
 * otisk = stejný kód, takže zelený běh plné sady nad ním platí i pro auditní bránu.
 * Null = mimo git (otisk nejde spolehlivě určit, brána pak testy vždy spustí).
 */
function treeFingerprint(string $rootDir): ?string
{
    $git = static function (array $args) use ($rootDir): ?string {
        $process = new Process(['git', ...$args], $rootDir);
        $process->setTimeout(60);
        $process->run();
        return $process->isSuccessful() ? $process->getOutput() : null;
    };
    $head = $git(['rev-parse', 'HEAD']);
    $diff = $git(['diff', 'HEAD', '--binary']);
    $untracked = $git(['ls-files', '--others', '--exclude-standard', '-z']);
    if ($head === null || $diff === null || $untracked === null) {
        return null;
    }
    $context = hash_init('sha256');
    hash_update($context, $head . "\0" . $diff . "\0");
    foreach (array_filter(explode("\0", $untracked)) as $file) {
        $path = $rootDir . DIRECTORY_SEPARATOR . $file;
        hash_update($context, $file . "\0" . (is_file($path) ? (string) hash_file('sha256', $path) : '') . "\0");
    }
    return hash_final($context);
}

function greenStampPath(string $apiDir): string
{
    return $apiDir . '/.phpunit.cache/green-full-suite.json';
}

/** Výsledek posledního běhu plné sady (i neúspěšného): otisk kódu a padlé třídy. */
function lastFullSuitePath(string $apiDir): string
{
    return $apiDir . '/.phpunit.cache/last-full-suite.json';
}

/**
 * Patří testovací třída do sady AuditCore? Sada je celý strom testů bez výjimek
 * z phpunit-audit.xml, takže stačí převést třídu na cestu a porovnat s výjimkami.
 */
function auditCoreContainsClass(string $apiDir, string $class): bool
{
    static $rules = null;
    if ($rules === null) {
        $xml = simplexml_load_file($apiDir . '/phpunit-audit.xml');
        $rules = ['dirs' => [], 'excludes' => []];
        foreach ($xml->testsuites->testsuite->directory ?? [] as $directory) $rules['dirs'][] = rtrim((string) $directory, '/') . '/';
        foreach ($xml->testsuites->testsuite->exclude ?? [] as $exclude) $rules['excludes'][] = (string) $exclude;
    }
    if (!str_starts_with($class, 'MyInvoice\\Tests\\')) return false;
    $path = 'tests/' . str_replace('\\', '/', substr($class, strlen('MyInvoice\\Tests\\'))) . '.php';
    if (!array_any($rules['dirs'], static fn (string $dir): bool => str_starts_with($path, $dir))) return false;
    return !array_any($rules['excludes'], static fn (string $exclude): bool => $path === $exclude || str_starts_with($path, rtrim($exclude, '/') . '/'));
}

/**
 * Třídy s padlým testem podle JUnit reportu (failure i error).
 *
 * @return list<string>
 */
function failedTestClasses(string $junitPath): array
{
    if (!is_file($junitPath)) {
        return [];
    }
    $xml = simplexml_load_file($junitPath);
    if ($xml === false) {
        return [];
    }
    $classes = [];
    foreach ($xml->xpath('//testcase[failure or error]') ?: [] as $testcase) {
        $class = (string) ($testcase['class'] ?? $testcase['classname'] ?? '');
        if ($class !== '') {
            $classes[$class] = true;
        }
    }
    return array_keys($classes);
}

/** @return array{shard:?string,arguments:list<string>,full_suite:bool,http_tail:bool} */
function parallelTestSelection(bool $application, ?string $suite, mixed $shardValue = null): array
{
    $shard = null;
    $current = null;
    if ($shardValue !== null) {
        if (!is_string($shardValue) || preg_match('/^([1-9][0-9]*)\/([1-9][0-9]*)$/D', $shardValue, $parts) !== 1) {
            throw new InvalidArgumentException('--shard vyžaduje K/N s celými čísly 1 <= K <= N a N >= 2.');
        }
        $current = filter_var($parts[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $total = filter_var($parts[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if ($current === false || $total === false || $current > $total) {
            throw new InvalidArgumentException('--shard vyžaduje K/N s celými čísly 1 <= K <= N a N >= 2.');
        }
        if (!$application && $suite !== 'Application') {
            throw new InvalidArgumentException('--shard lze použít pouze s --application nebo --testsuite=Application.');
        }
        $shard = $current . '/' . $total;
    }

    return [
        'shard' => $shard,
        'arguments' => $shard === null ? [] : ['--shard=' . $shard, '--shard-test-distribution=round-robin'],
        'full_suite' => $shard === null && !$application && ($suite === null || $suite === ''),
        'http_tail' => ($current === null || $current === 1)
            && ($application || $suite === null || $suite === '' || in_array($suite, ['Application', 'Integration', 'AuditCore'], true)),
    ];
}

if (defined('MYINVOICE_PARALLEL_RUNNER_FUNCTIONS_ONLY')) {
    return;
}

require_once dirname(__DIR__) . '/tests/Support/ParallelRuntime.php';

$options = getopt('', ['processes::', 'source::', 'keep-databases', 'testsuite::', 'application', 'timings::', 'log-junit::', 'shard::', 'rerun-failures', 'green-check', 'audit-check']);
if (in_array('--shard=', $_SERVER['argv'], true)) {
    $options['shard'] = '';
}
if (in_array('--help', $_SERVER['argv'], true) || in_array('-h', $_SERVER['argv'], true)) {
    fwrite(STDOUT, "Použití: php api/bin/test-parallel.php [--processes=N] [--source=DB] [--keep-databases] [--timings=PATH] [--log-junit=PATH] [--rerun-failures] [--shard=K/N] [--testsuite=Application|Architecture|Invariants|AuditCore|--application]\n"
        . "        php api/bin/test-parallel.php --green-check   (exit 0 = plná sada už prošla nad stejným kódem)\n"
        . "        php api/bin/test-parallel.php --audit-check   (výsledek AuditCore z plné sady nad stejným kódem: 0 = bez pádů, 2 = padlo, 1 = běh chybí)\n");
    exit(0);
}

if (array_key_exists('shard', $options) && (array_key_exists('green-check', $options) || array_key_exists('audit-check', $options))) {
    fail('--shard nelze kombinovat s --green-check ani --audit-check.');
}

// AuditCore je podmnožina plné sady. Proběhla-li plná sada nad stejným kódem, její výsledek
// rozhoduje i o AuditCore a opakovat ji nemá smysl: brána jen přečte, které třídy padly.
if (array_key_exists('audit-check', $options)) {
    $apiDir = dirname(__DIR__);
    $last = is_file(lastFullSuitePath($apiDir)) ? json_decode((string) file_get_contents(lastFullSuitePath($apiDir)), true) : null;
    $current = treeFingerprint(dirname(__DIR__, 2));
    if ($current === null || !is_array($last) || ($last['fingerprint'] ?? null) !== $current || !is_array($last['failed_classes'] ?? null)) {
        fwrite(STDOUT, "[PARALLEL TEST] Pro aktuální kód výsledek plné sady není.\n");
        exit(1);
    }
    $core = array_values(array_filter($last['failed_classes'], static fn (string $class): bool => auditCoreContainsClass($apiDir, $class)));
    $outside = count($last['failed_classes']) - count($core);
    if ($core === []) {
        fwrite(STDOUT, '[PARALLEL TEST] Plná sada nad stejným kódem (' . (string) ($last['finished_at'] ?? '') . '): AuditCore bez pádů'
            . ($outside > 0 ? ", mimo jádro padlo {$outside} tříd" : '') . ".\n");
        exit(0);
    }
    fwrite(STDOUT, '[PARALLEL TEST] Plná sada nad stejným kódem (' . (string) ($last['finished_at'] ?? '') . '): v AuditCore padlo '
        . count($core) . " tříd:\n  - " . implode("\n  - ", $core) . "\n");
    exit(2);
}

// Zelený otisk: plná sada (všechny testsuity) prošla nad přesně tímhle kódem. Brána ho
// použije, aby kompletní sadu nepouštěla podruhé hned po běhu před vydáním.
if (array_key_exists('green-check', $options)) {
    $stampPath = greenStampPath(dirname(__DIR__));
    $stamp = is_file($stampPath) ? json_decode((string) file_get_contents($stampPath), true) : null;
    $current = treeFingerprint(dirname(__DIR__, 2));
    if ($current !== null && is_array($stamp) && ($stamp['fingerprint'] ?? null) === $current) {
        fwrite(STDOUT, '[PARALLEL TEST] Plná sada prošla nad stejným kódem ' . (string) ($stamp['finished_at'] ?? '') . ".\n");
        exit(0);
    }
    fwrite(STDOUT, "[PARALLEL TEST] Pro aktuální kód zelený běh plné sady není.\n");
    exit(1);
}

foreach (['timings', 'log-junit'] as $reportOption) {
    if (in_array('--' . $reportOption . '=', $_SERVER['argv'], true)) {
        $options[$reportOption] = '';
    }
}

$suite = $options['testsuite'] ?? null;
$application = array_key_exists('application', $options);
if ($application && is_string($suite) && $suite !== '') {
    fail('--application a --testsuite nelze kombinovat.');
}
if (is_string($suite) && $suite !== '' && !in_array($suite, ['Application', 'Architecture', 'Invariants', 'AuditCore'], true)) {
    fail('--testsuite podporuje jen Application, Architecture, Invariants nebo AuditCore.');
}
$rerunFailures = array_key_exists('rerun-failures', $options);
try {
    $selection = parallelTestSelection($application, $suite, $options['shard'] ?? null);
} catch (InvalidArgumentException $error) {
    fail($error->getMessage());
}
$fullSuite = $selection['full_suite'];
// Otisk se bere PŘED během: změna kódu během testů nesmí dostat zelené razítko.
$fingerprint = $fullSuite ? treeFingerprint(dirname(__DIR__, 2)) : null;

$timingPath = null;
if (array_key_exists('timings', $options)) {
    try {
        $timingPath = reportOutputPath($options['timings'], (string) getcwd(), '--timings');
    } catch (Throwable $e) {
        fail($e->getMessage());
    }
}

$junitPaths = [];
if (array_key_exists('log-junit', $options)) {
    try {
        $junitPaths = junitLogPaths($options['log-junit'], (string) getcwd());
    } catch (Throwable $e) {
        fail($e->getMessage());
    }
}

$rootDir = dirname(__DIR__, 2);
$apiDir = dirname(__DIR__);
$config = sourceConfig($rootDir);
$dbConfig = $config['db'];
$configuredDb = (string) ($dbConfig['name'] ?? '');
$source = (string) ($options['source'] ?? getenv('MYINVOICE_DB_NAME') ?: ($configuredDb . '_test'));
assertTestDatabaseName($source, 'Zdroj');
if ($source === $configuredDb) {
    fail('Zdroj nesmí být databáze z cfg.php.');
}

$availableProcessors = (int) (getenv('NUMBER_OF_PROCESSORS') ?: 0);
$defaultProcesses = $availableProcessors > 0
    ? min(8, max(2, (int) floor($availableProcessors * 0.75)))
    : 4;
$processes = (int) ($options['processes'] ?? $defaultProcesses);
if ($processes < 2 || $processes > 16) {
    fail('--processes musí být mezi 2 a 16.');
}

$runId = bin2hex(random_bytes(6));
$prefix = preg_replace('/_test$/', '_parallel_' . $runId, $source);
if (!is_string($prefix) || $prefix === '') {
    fail('Nelze odvodit prefix paralelních databází.');
}
$databases = [];
for ($worker = 1; $worker <= $processes; $worker++) {
    $database = $prefix . '_' . $worker . '_test';
    assertTestDatabaseName($database, 'Cíl');
    if (strlen($database) > 64) {
        fail('Odvozený název paralelní DB je delší než 64 znaků. Použij kratší --source.');
    }
    $databases[] = $database;
}

$dsn = sprintf(
    'mysql:host=%s;port=%d;charset=utf8mb4',
    (string) ($dbConfig['host'] ?? '127.0.0.1'),
    (int) ($dbConfig['port'] ?? 3306),
);
$pdo = new PDO(
    $dsn,
    (string) ($dbConfig['user'] ?? ''),
    (string) ($dbConfig['pass'] ?? ''),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$keepDatabases = array_key_exists('keep-databases', $options);
$environment = getenv();
if (!is_array($environment)) {
    $environment = [];
}
$runtimeRoot = \MyInvoice\Tests\Support\ParallelRuntime::createRoot($runId);
$environment['MYINVOICE_PARALLEL_RUNTIME_ROOT'] = $runtimeRoot;
$environment['MYINVOICE_PARALLEL_TEMP_BASE'] = sys_get_temp_dir();
unset($environment['TEST_TOKEN'], $environment['UNIQUE_TEST_TOKEN']);
$parallelEnvironment = array_replace($environment, [
    'MYINVOICE_PARALLEL_DB_PREFIX' => $prefix,
    'MYINVOICE_DB_NAME' => $source,
]);
// Sada auditní brány má vlastní konfiguraci: překrývá se s ostatními sadami a ve společném
// souboru by PHPUnit hlásil každý test jako duplicitu (viz phpunit-audit.xml).
$parallelConfig = $apiDir . ($suite === 'AuditCore' ? '/phpunit-audit.xml' : '/phpunit-parallel.xml');

$timings = ['run_id' => $runId, 'processes' => $processes, 'phases' => []];
if ($selection['shard'] !== null) {
    $timings['shard'] = $selection['shard'];
}
$started = hrtime(true);
$phase = static function (string $name, callable $action) use (&$timings): mixed {
    $start = hrtime(true);
    try {
        return $action();
    } finally {
        $timings['phases'][$name] = (hrtime(true) - $start) / 1e9;
    }
};
$exitCode = 1;
try {
    // Bootstrap jednou aplikuje případné nové migrace a srovná seed zdrojové
    // DB do očekávaného testovacího stavu. Klony tak začínají stejně jako běžný
    // sériový běh, jen bez čtyřnásobného migrátoru a seedování.
    fwrite(STDOUT, "[PARALLEL TEST] Připravuji zdrojovou testovací DB {$source}.\n");
    $sourceEnvironment = array_replace($environment, ['MYINVOICE_DB_NAME' => $source]);
    unset($sourceEnvironment['MYINVOICE_PARALLEL_DB_PREFIX']);
    if ($phase('source_bootstrap', fn () => runProcess(
        [
            PHP_BINARY,
            '-d', 'memory_limit=1G',
            '-r', 'require $argv[1];',
            $apiDir . '/tests/bootstrap.php',
        ],
        $apiDir,
        $sourceEnvironment,
    )) !== 0) {
        throw new RuntimeException('Příprava zdrojové testovací DB selhala.');
    }

    fwrite(STDOUT, "[PARALLEL TEST] Klonuji {$source} pro {$processes} workery (bez migrací a seedování).\n");
    $plan = $phase('source_clone_plan', fn () => sourceClonePlan($pdo, $source));
    foreach ($databases as $worker => $database) {
        $phase('clone_' . ($worker + 1), fn () => cloneDatabase($pdo, $plan, $database));
    }

    $paraTest = $apiDir . '/vendor/brianium/paratest/bin/paratest';
    $command = [
        PHP_BINARY,
        $paraTest,
        '--configuration=' . $parallelConfig,
        '--processes=' . $processes,
        '--max-batch-size=250',
        '--order-by=duration-descending',
        ...$selection['arguments'],
        '--exclude-group=http-integration',
        '--colors=auto',
    ];
    // Zopakování padlých tříd potřebuje vědět, které padly — bez vlastního reportu
    // si JUnit zapíše do runtime adresáře běhu.
    // Plná sada potřebuje padlé třídy i pro --audit-check auditní brány.
    $paratestJunit = $junitPaths['parallel'] ?? (($rerunFailures || $fullSuite) ? $runtimeRoot . '/paratest-junit.xml' : null);
    if ($paratestJunit !== null) {
        $command[] = '--log-junit=' . $paratestJunit;
    }
    if ($application) {
        $command[] = '--testsuite=Application';
    } elseif (is_string($suite) && $suite !== '') {
        $command[] = '--testsuite=' . $suite;
    }
    $exitCode = $phase('paratest', fn () => runProcess($command, $apiDir, $parallelEnvironment));

    // Testy, které spouštějí podproces (CLI, cron, migrace), na Windows pod zátěží
    // osmi workerů občas nedostanou proc_open(). Padlé třídy se proto jednou zopakují
    // sériově nad zdrojovou DB; projdou-li, běh je zelený a flaky třídy se vypíšou.
    if ($exitCode !== 0 && $rerunFailures && $paratestJunit !== null) {
        $failedClasses = failedTestClasses($paratestJunit);
        if ($failedClasses !== [] && count($failedClasses) <= 20) {
            fwrite(STDOUT, '[PARALLEL TEST] Opakuji sériově ' . count($failedClasses) . " padlých tříd.\n");
            $rerunEnvironment = array_replace($environment, ['MYINVOICE_DB_NAME' => $source]);
            unset($rerunEnvironment['MYINVOICE_PARALLEL_DB_PREFIX']);
            $filter = '/^(?:' . implode('|', array_map(
                static fn (string $class): string => preg_quote($class, '/'),
                $failedClasses,
            )) . ')::/';
            $exitCode = $phase('rerun_failures', fn () => runProcess(
                [PHP_BINARY, $apiDir . '/vendor/phpunit/phpunit/phpunit', '--configuration=' . $parallelConfig,
                 '--exclude-group=http-integration', '--colors=auto', '--filter=' . $filter,
                 ...($junitPaths !== [] ? ['--log-junit=' . $junitPaths['rerun']] : []),
                 ...($application ? ['--testsuite=Application'] : (is_string($suite) && $suite !== '' ? ['--testsuite=' . $suite] : []))],
                $apiDir,
                $rerunEnvironment,
            ));
            if ($exitCode === 0) {
                $timings['flaky_classes'] = $failedClasses;
                fwrite(STDOUT, "[PARALLEL TEST] FLAKY (paralelně padly, sériově prošly):\n  - "
                    . implode("\n  - ", $failedClasses) . "\n");
            }
        }
    }

    // Black-box HTTP testy nelze sdílet mezi workery: běžící server má jednu DB.
    // Spouštějí se proto až po ParaTestu nad původní izolovanou testovací DB.
    if ($exitCode === 0 && $selection['http_tail']) {
        $httpEnvironment = array_replace($environment, ['MYINVOICE_DB_NAME' => $source]);
        unset($httpEnvironment['MYINVOICE_PARALLEL_DB_PREFIX']);
        $exitCode = $phase('http_tail', fn () => runProcess(
            [
                PHP_BINARY,
                $apiDir . '/vendor/phpunit/phpunit/phpunit',
                '--configuration=' . $parallelConfig,
                '--group=http-integration',
                '--colors=auto',
                ...($junitPaths !== [] ? ['--log-junit=' . $junitPaths['http']] : []),
            ],
            $apiDir,
            $httpEnvironment,
        ));
    }
} catch (Throwable $e) {
    $details = $e->getMessage();
    for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
        $details .= ' — ' . $previous->getMessage();
    }
    fwrite(STDERR, '[PARALLEL TEST] ' . $details . "\n");
    $exitCode = 1;
    $runCrashed = true;
} finally {
    // Padlé třídy plné sady pro --audit-check. Neznámý výsledek (pád běhu, nenulový exit bez
    // padlé třídy v JUnit, např. fatální chyba workeru) se nezapíše a brána sadu pustí sama.
    $fullSuiteFailures = null;
    if ($fullSuite && !isset($runCrashed) && isset($paratestJunit) && is_file($paratestJunit)) {
        $failed = $exitCode === 0 ? [] : failedTestClasses($paratestJunit);
        $fullSuiteFailures = $exitCode !== 0 && $failed === [] ? null : $failed;
    }
    if ($exitCode !== 0) {
        foreach (glob($runtimeRoot . '/worker-*/log/php-errors.log') ?: [] as $errorLog) {
            foreach (file($errorLog, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_contains($line, 'PHP Fatal error:')) {
                    fwrite(STDERR, '[PARALLEL TEST] ' . basename(dirname($errorLog, 2)) . ': ' . $line . "\n");
                }
            }
        }
    }
    try {
        $phase('cleanup', function () use ($keepDatabases, $databases, $pdo, $runtimeRoot): void {
            if ($keepDatabases) {
                fwrite(STDOUT, "[PARALLEL TEST] Klony a runtime ponechány: {$runtimeRoot}\n");
                return;
            }
            try {
                foreach ($databases as $database) {
                    \MyInvoice\Service\Anonymization\DatabaseCloner::dropDatabase($pdo, $database);
                }
            } finally {
                \MyInvoice\Tests\Support\ParallelRuntime::removeRoot($runtimeRoot);
            }
        });
    } catch (Throwable $e) {
        fwrite(STDERR, '[PARALLEL TEST] Cleanup selhal: ' . $e->getMessage() . "\n");
        $exitCode = 1;
    }
    $stampPath = greenStampPath($apiDir);
    if ($fullSuite && $exitCode === 0 && $fingerprint !== null && $fingerprint === treeFingerprint($rootDir)) {
        @mkdir(dirname($stampPath), 0770, true);
        file_put_contents($stampPath, json_encode([
            'fingerprint' => $fingerprint,
            'finished_at' => date('Y-m-d H:i:s'),
            'run_id'      => $runId,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    } elseif ($fullSuite && is_file($stampPath)) {
        @unlink($stampPath);
    }
    if ($fullSuite) {
        $lastPath = lastFullSuitePath($apiDir);
        if ($fullSuiteFailures !== null && $fingerprint !== null && $fingerprint === treeFingerprint($rootDir)) {
            @mkdir(dirname($lastPath), 0770, true);
            sort($fullSuiteFailures);
            file_put_contents($lastPath, json_encode([
                'fingerprint'    => $fingerprint,
                'finished_at'    => date('Y-m-d H:i:s'),
                'run_id'         => $runId,
                'exit_code'      => $exitCode,
                'failed_classes' => $fullSuiteFailures,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        } elseif (is_file($lastPath)) {
            @unlink($lastPath);
        }
    }
    $timings['total_seconds'] = (hrtime(true) - $started) / 1e9;
    $timings['exit_code'] = $exitCode;
    $timings['runner_peak_memory_bytes'] = memory_get_peak_usage(true);
    $timings['test_discovery'] = 'included_in_paratest';
    $timingPath ??= $apiDir . '/.phpunit.cache/parallel-' . $runId . '.json';
    if (!is_dir(dirname($timingPath))) {
        mkdir(dirname($timingPath), 0770, true);
    }
    if (file_put_contents($timingPath, json_encode($timings, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n") === false) {
        fwrite(STDERR, "[PARALLEL TEST] Nelze zapsat měření.\n");
        $exitCode = 1;
    } else {
        fwrite(STDOUT, "[PARALLEL TEST] Měření: {$timingPath}\n");
    }
}

exit($exitCode);
