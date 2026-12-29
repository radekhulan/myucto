<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollSigningProfileRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzSoftwareIdentification;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzVrepClient;
use MyInvoice\Service\Signing\PersonalCertificateVaultService;
use MyInvoice\Service\Auth\SecretEncryption;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli' || !preg_match('/^(?:myinvoice_ci|myucto_wt_[a-z0-9_]+)_test$/D', (string) getenv('MYINVOICE_DB_NAME'))) {
    throw new RuntimeException('Izolovaná databáze musí být určena v konfiguraci.');
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$container = Bootstrap::buildContainer();
$repository = $container->get(PayrollSubmissionTransportAttemptRepository::class);
$pdo = $container->get(Connection::class)->pdo();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== getenv('MYINVOICE_DB_NAME')) {
    throw new RuntimeException('Nesprávná testovací databáze.');
}
[$mode, $supplier, $submission, $key] = array_pad(array_slice($argv, 1), 4, null);
$xml = '<jmhz/>';
if ($mode === 'competing') {
    $dispatch = new JmhzDispatchService(
        $repository,
        $container->get(PayrollSigningProfileRepository::class),
        $container->get(PersonalCertificateVaultService::class),
        $container->get(SecretEncryption::class),
        new JmhzSoftwareIdentification('MyÚčto.cz', '8.0.0'),
        new JmhzVrepClient(new Client(['handler' => new MockHandler([])]), 'test'),
    );
    try {
        $outcome = $dispatch->send((int) $supplier, 'test', (int) $submission, $xml, '1100001237', (string) $key, null);
        echo 'replay:' . $outcome->attempt['id'] . ':' . $outcome->attempt['status'];
    } catch (DomainException $error) {
        echo 'blocked:' . $error->getMessage();
    }
    exit;
}

$supplier = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
$key = 'vrep-concurrency-probe:' . bin2hex(random_bytes(8));
$hash = hash('sha256', $key);
$obligation = null;
$submission = null;
try {
    $pdo->prepare(
        'INSERT INTO payroll_obligations (supplier_id, environment, agenda_code, subject_type,
         subject_reference, period_start, period_end, obligation_kind, preferred_channel, source_event_type,
         source_event_reference, source_event_hash, request_fingerprint, idempotency_key_hash)
         VALUES (?, "test", "JMHZ", "office", ?, "2026-07-01", "2026-07-31", "regular", "vrep_apep",
         "payroll_run_approved", ?, ?, ?, UNHEX(?))',
    )->execute([$supplier, $key, $key, $hash, $hash, $hash]);
    $obligation = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO payroll_submissions (supplier_id, environment, obligation_id, submission_kind,
         channel, status, source_snapshot_hash, request_fingerprint, idempotency_key_hash)
         VALUES (?, "test", ?, "regular", "vrep_apep", "prepared", ?, ?, UNHEX(?))',
    )->execute([$supplier, $obligation, $hash, $hash, $hash]);
    $submission = (int) $pdo->lastInsertId();

    $repository->withVrepDispatchLock($supplier, 'test', $submission, function (bool $owned) use ($repository, $supplier, $submission, $key, $xml): void {
        if (!$owned) {
            throw new RuntimeException('První proces nezískal zámek.');
        }
        $reservation = $repository->reserveVrep(
            $supplier, 'test', $submission, 'vrep_apep', 1, $key, hash('sha256', $xml), null,
        );
        $same = new Process([PHP_BINARY, __FILE__, 'competing', (string) $supplier, (string) $submission, $key]);
        $different = new Process([PHP_BINARY, __FILE__, 'competing', (string) $supplier, (string) $submission, $key . '-different']);
        $same->start();
        $different->start();
        $same->wait();
        $different->wait();
        if (!$same->isSuccessful() || !$different->isSuccessful()) {
            throw new RuntimeException($same->getErrorOutput() . $different->getErrorOutput());
        }
        if ($same->getOutput() !== 'replay:' . $reservation['attempt']['id'] . ':possibly_delivered'
            || !str_starts_with($different->getOutput(), 'blocked:Přenos tohoto podání právě probíhá')
            || count($repository->listForSubmission($supplier, 'test', $submission)) !== 1
        ) {
            throw new RuntimeException($same->getOutput() . ' ' . $different->getOutput());
        }
        echo "Současný stejný klíč vrátil rezervaci, druhý klíč byl blokován. V evidenci zůstal jeden pokus.\n";
    });

    $different = new Process([PHP_BINARY, __FILE__, 'competing', (string) $supplier, (string) $submission, $key . '-after']);
    $different->mustRun();
    if (!str_starts_with($different->getOutput(), 'blocked:Podání možná doručeno')) {
        throw new RuntimeException($different->getOutput());
    }
    echo "Po zániku vlastníka zůstal odlišný klíč blokovaný stavem možného doručení.\n";
} finally {
    if ($submission !== null) {
        foreach ($repository->listForSubmission($supplier, 'test', $submission) as $attempt) {
            $repository->delete($attempt['id'], $attempt['row_version']);
        }
        $pdo->prepare('DELETE FROM payroll_submissions WHERE supplier_id = ? AND id = ?')->execute([$supplier, $submission]);
    }
    if ($obligation !== null) {
        $pdo->prepare('DELETE FROM payroll_obligations WHERE supplier_id = ? AND id = ?')->execute([$supplier, $obligation]);
    }
}
