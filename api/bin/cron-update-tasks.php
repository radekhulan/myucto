<?php

declare(strict_types=1);

/**
 * Aktualizace aplikace: dotažení historie podle běžící verze, odeslání a opakování upozornění
 * a automatická aktualizace v nastavenou hodinu (Systém → Aktualizace). Každých 5 minut.
 *
 *   php api/bin/cron-update-tasks.php
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Cron\CronPreflight;
use MyInvoice\Service\Cron\CronRun;
use MyInvoice\Service\Update\UpdateCenter;

$pdo = (new Connection(Config::load(Bootstrap::rootDir())))->pdo();
$run = CronRun::start($pdo, 'cron-update-tasks');
if (!CronPreflight::hasUpdateTasks($pdo)) {
    $run->finish('ok', null, null, 0, false);
    exit(0);
}

try {
    $report = Bootstrap::buildContainer()->get(UpdateCenter::class)->tick(new DateTimeImmutable());
    echo json_encode($report, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    $didWork = $report['finished'] > 0 || $report['sent'] > 0 || $report['failed'] > 0 || isset($report['auto']);
    $run->finish('ok', $report, null, 0, $didWork);
} catch (Throwable $e) {
    fwrite(STDERR, '[cron-update-tasks] FAILED: ' . $e->getMessage() . PHP_EOL);
    $run->finish('error', null, $e->getMessage(), 1);
    exit(1);
}
