<?php

declare(strict_types=1);

/**
 * Statická kontrola chyb, které za běhu končí výjimkou: špatný typ nebo počet
 * argumentů, neexistující třída, metoda, funkce nebo vlastnost.
 *
 * Skripty v api/bin nemá kdo zavolat z testů a chybové větve mezd se dostanou ke
 * slovu jen výjimečně. TypeError v nich proto vydrží, dokud skript nepustí správce
 * nad ostrými daty. Tahle kontrola je projde všechny, i ty bez testu.
 *
 * Ostatní nálezy PHPStanu (zbytečné podmínky, nepřesný PHPDoc) neřeší. Seznam výjimek
 * nemá: nález se opravuje v kódu, nebo v PHPDocu, který tvrdí něco jiného než kód.
 *
 * Použití: php api/bin/check-runtime-types.php
 * Návratový kód: 0 bez nálezu, 1 nález, 2 kontrola neproběhla.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

const FATAL_IDENTIFIERS = [
    'argument.type', 'argument.missing', 'argument.unknown', 'arguments.count',
    'class.notFound', 'classConstant.notFound', 'constant.notFound', 'function.notFound',
    'method.notFound', 'method.private', 'method.protected', 'property.notFound', 'property.private',
    'return.missing', 'return.type', 'staticMethod.notFound', 'staticProperty.notFound',
];

$api = dirname(__DIR__);
$cache = sys_get_temp_dir() . '/myucto-phpstan-' . hash('xxh32', $api);
$config = tempnam(sys_get_temp_dir(), 'phpstan-') . '.neon';
file_put_contents($config, "includes:\n    - {$api}/phpstan/runtime.neon\nparameters:\n    tmpDir: {$cache}\n");

$process = proc_open(
    [PHP_BINARY, '-d', 'memory_limit=4G', $api . '/vendor/bin/phpstan', 'analyse',
        '-c', $config, '--no-progress', '--error-format=json'],
    [1 => ['pipe', 'w'], 2 => ['file', $config . '.err', 'w']],
    $pipes,
    $api,
);
$output = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';
if (is_resource($process)) {
    proc_close($process);
}
$stderr = (string) @file_get_contents($config . '.err');
array_map(static fn (string $file): bool => @unlink($file), [$config, $config . '.err', substr($config, 0, -5)]);

$report = json_decode($output, true);
if (!is_array($report) || !isset($report['files']) || ($report['errors'] ?? []) !== []) {
    fwrite(STDERR, "Statická kontrola neproběhla.\n" . $stderr . implode("\n", $report['errors'] ?? []) . "\n");
    exit(2);
}

$found = 0;
foreach ($report['files'] as $file => $result) {
    foreach ($result['messages'] as $message) {
        if (!in_array($message['identifier'] ?? '', FATAL_IDENTIFIERS, true)) {
            continue;
        }
        $found++;
        printf("%s:%d [%s]\n    %s\n", str_replace($api . '/', 'api/', $file), $message['line'], $message['identifier'], $message['message']);
    }
}

echo $found === 0 ? "Bez nálezu.\n" : "\nNálezů: {$found}\n";
exit($found === 0 ? 0 : 1);
