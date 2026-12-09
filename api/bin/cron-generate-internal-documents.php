<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Recurring\InternalDocumentScheduleService;
use MyInvoice\Service\Cron\CronRun;

// Opakované interní doklady: založí doklady s termínem do dneška (koncept, nebo rovnou
// zaúčtovaný doklad podle rozvrhu). Idempotentní, opakovaný běh nic nezdvojí.
$dryRun = in_array('--dry-run', array_slice($argv, 1), true);
if (count(array_diff(array_slice($argv, 1), ['--dry-run'])) > 0) {
    fwrite(STDERR, "Unknown argument.\n");
    exit(1);
}

$container = Bootstrap::buildContainer();
$pdo = $container->get(Connection::class)->pdo();
$service = $container->get(InternalDocumentScheduleService::class);
$through = (new DateTimeImmutable('today'))->format('Y-m-d');
$run = $dryRun ? null : CronRun::start($pdo, 'cron-generate-internal-documents');
$report = ['schedules' => 0, 'generated' => 0, 'posted' => 0, 'post_errors' => 0, 'errors' => 0, 'through' => $through, 'dry_run' => $dryRun];
$stmt = $pdo->prepare("SELECT id, supplier_id FROM internal_document_schedules
    WHERE status = 'active' AND starts_on <= ? AND (ends_on IS NULL OR ends_on >= starts_on)
    ORDER BY supplier_id, id");
$stmt->execute([$through]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $schedule) {
    $report['schedules']++;
    if ($dryRun) continue;
    try {
        $result = $service->generate((int) $schedule['supplier_id'], (int) $schedule['id'], $through, null,
            ['ip' => null, 'user_agent' => 'cron-generate-internal-documents']);
        $report['generated'] += count($result['created_ids']);
        $report['posted'] += count($result['posted_ids']);
        $report['post_errors'] += count($result['errors']);
    } catch (\Throwable $e) {
        $report['errors']++;
        fwrite(STDERR, "Schedule {$schedule['id']}: {$e->getMessage()}\n");
    }
}
$status = $report['errors'] > 0 ? 'error' : 'ok';
$run?->finish($status, $report, null, $report['errors'] > 0 ? 2 : 0,
    $report['generated'] > 0 || $report['posted'] > 0 || $report['errors'] > 0 || $report['post_errors'] > 0);
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($report['errors'] > 0 ? 2 : 0);
