<?php

declare(strict_types=1);

/**
 * Worker převodu starších zápisů na dvojice (náhled nanečisto i provedení).
 *
 * Použití:
 *   php api/bin/journal-pair-conversion-worker.php --run-id=N
 *
 * Spouští ho JournalPairConversionService na pozadí hned po založení běhu. Zpracuje
 * jen běh ve stavu `queued` (převzetí je atomické, dva workery téhož běhu nevadí);
 * průběh a výsledek zapisuje do `journal_pair_conversion_runs`. Zrušený běh skončí
 * po rozpracované dávce. Opakovaný převod je bezpečný: rozdělené zápisy už jsou
 * dvojice a přeskočí se.
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Accounting\Pair\JournalPairConversionJob;

$runId = null;
$dataDir = null;
$expectedDb = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--run-id=')) {
        $runId = (int) substr($arg, strlen('--run-id='));
    } elseif (str_starts_with($arg, '--data-dir=')) {
        $dataDir = substr($arg, strlen('--data-dir='));
    } elseif (str_starts_with($arg, '--expected-db=')) {
        $expectedDb = substr($arg, strlen('--expected-db='));
    } else {
        fwrite(STDERR, "Unsupported argument.\n");
        exit(1);
    }
}
if ($runId === null || $runId <= 0 || $expectedDb === '' || $dataDir === '') {
    fwrite(STDERR, "Usage: php journal-pair-conversion-worker.php --run-id=N [--data-dir=PATH] [--expected-db=NAME]\n");
    exit(1);
}
if ($dataDir !== null && !putenv('MYINVOICE_DATA_DIR=' . $dataDir)) {
    fwrite(STDERR, "Unable to set the worker runtime directory.\n");
    exit(1);
}

set_time_limit(0);
ignore_user_abort(true);

try {
    $container = Bootstrap::buildContainer();
    if ($expectedDb !== null && $expectedDb !== (string) $container->get(Config::class)->get('db.name', '')) {
        fwrite(STDERR, "Worker database does not match the application database.\n");
        exit(4);
    }
    $container->get(JournalPairConversionJob::class)->run($runId);
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] run #{$runId}: " . $e->getMessage() . "\n");
    exit(5);
}
exit(0);
