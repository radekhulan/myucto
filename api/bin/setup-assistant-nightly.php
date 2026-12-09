<?php

declare(strict_types=1);

/**
 * Noční příprava návrhů asistenta nastavení účetnictví (jen návrhy, nic neschvaluje).
 *
 *   php api/bin/setup-assistant-nightly.php [--supplier=<id>] [--dry-run]
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Setup\AccountingSetupNightlyAnalysis;
use MyInvoice\Service\Cron\CronRun;

$supplier = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--supplier=')) {
        $supplier = (int) substr($arg, strlen('--supplier='));
    }
}
if ($supplier !== null && $supplier <= 0) {
    fwrite(STDERR, "Použití: php api/bin/setup-assistant-nightly.php [--supplier=<id>] [--dry-run]\n");
    exit(2);
}
$dryRun = in_array('--dry-run', $argv, true);

$container = Bootstrap::buildContainer();
$run = defined('MYINVOICE_CRON_SCRIPT')
    ? CronRun::start($container->get(Connection::class)->pdo(), (string) MYINVOICE_CRON_SCRIPT)
    : null;
try {
    $report = $container->get(AccountingSetupNightlyAnalysis::class)
        ->run($supplier === null ? null : [$supplier], null, $dryRun);
    printf("%sAsistent nastavení: zkontrolováno %d firem, analýza %s u %d\n",
        $dryRun ? '[DRY-RUN] ' : '', $report['checked'], $dryRun ? 'by proběhla' : 'proběhla', count($report['started']));
    foreach ($report['skipped'] as $reason => $count) {
        printf("  přeskočeno %-18s %d×\n", $reason, $count);
    }
    foreach ($report['failed'] as $supplierId => $error) {
        printf("  chyba u firmy %d: %s\n", $supplierId, $error);
    }
    $failed = $report['failed'] !== [];
    $run?->finish($failed ? 'error' : 'ok', $report + ['dry_run' => $dryRun], null, $failed ? 1 : 0);
    if ($failed) {
        exit(1);
    }
} catch (Throwable $e) {
    $run?->finish('error', ['error' => $e->getMessage(), 'dry_run' => $dryRun], $e->getMessage(), 1);
    throw $e;
}
