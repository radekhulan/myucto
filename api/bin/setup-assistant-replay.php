<?php

declare(strict_types=1);

/**
 * Přehrání návrhů asistenta nastavení účetnictví na zaúčtované historii firmy.
 *
 *   php api/bin/setup-assistant-replay.php --run=<id> [--test-from=YYYY-MM-DD]
 *   php api/bin/setup-assistant-replay.php --supplier=<id> --analyse [--date-to=YYYY-MM-DD]
 *                                          [--test-from=YYYY-MM-DD] [--user=<id>]
 *
 * S --analyse nejdřív proběhne nová analýza (založí běh s návrhy, nic neschvaluje),
 * s --date-to se učí jen z dokladů do toho dne a --test-from pak měří přesnost
 * na pozdějších dokladech. Výstup je JSON s počty návrhů, přesností bankovních
 * pravidel, návrhy na saldokontu a přesností pravidel nákladů.
 */

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingSetupRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Accounting\Setup\AccountingSetupAnalysisService;
use MyInvoice\Service\Accounting\Setup\AccountingSetupReplayService;

function replayArg(array $argv, string $key): ?string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, "--{$key}=")) {
            return substr($arg, strlen($key) + 3);
        }
    }
    return null;
}

$date = static fn (?string $value): bool => $value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
$runId = (int) (replayArg($argv, 'run') ?? 0);
$supplierId = (int) (replayArg($argv, 'supplier') ?? 0);
$analyse = in_array('--analyse', $argv, true);
$dateTo = replayArg($argv, 'date-to');
$testFrom = replayArg($argv, 'test-from');
if ((($runId <= 0) === (!$analyse || $supplierId <= 0)) || !$date($dateTo) || !$date($testFrom)) {
    fwrite(STDERR, "Použití: php api/bin/setup-assistant-replay.php --run=<id> [--test-from=YYYY-MM-DD]\n"
        . "         php api/bin/setup-assistant-replay.php --supplier=<id> --analyse [--date-to=YYYY-MM-DD] [--test-from=YYYY-MM-DD] [--user=<id>]\n");
    exit(2);
}

$container = Bootstrap::buildContainer();
$started = microtime(true);
if ($analyse) {
    $userId = (int) (replayArg($argv, 'user') ?? 0);
    if ($userId <= 0) {
        $stmt = $container->get(Connection::class)->pdo()->prepare(
            'SELECT created_by FROM accounting_setup_runs WHERE supplier_id = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$supplierId]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
    }
    if ($userId <= 0) {
        fwrite(STDERR, "Firma zatím nemá žádný běh asistenta, zadejte --user=<id>.\n");
        exit(2);
    }
    $jobs = $container->get(ImportJobRepository::class);
    $jobId = $jobs->create($supplierId, 'accounting_setup_analysis', [
        'date_from' => null,
        'date_to' => $dateTo,
        'months_back' => 60,
        'use_ai' => false,
    ], $userId);
    $container->get(AccountingSetupAnalysisService::class)->run($jobId);
    $run = $container->get(AccountingSetupRepository::class)->runByJob($jobId);
    if ($run === null) {
        $job = $jobs->findById($jobId);
        fwrite(STDERR, 'Analýza neproběhla: ' . (string) ($job['error'] ?? $job['status'] ?? 'neznámý stav') . "\n");
        exit(1);
    }
    $runId = (int) $run['id'];
}

$result = $container->get(AccountingSetupReplayService::class)->replay($runId, $testFrom);
$result['seconds'] = round(microtime(true) - $started, 1);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
