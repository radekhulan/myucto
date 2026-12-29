<?php

declare(strict_types=1);

/**
 * Ladění převodu z ABRA Flexi nad lokální kopií databáze firmy.
 *
 * Spustí stejnou úlohu jako průvodce převodu (počáteční převod nebo načtení nových dat),
 * ale synchronně a s úplnou souborovou cache odpovědí ABRA Flexi. Zdroj má denní limit
 * požadavků, proto se data stáhnou jednou a další běhy je přehrávají (s --offline vůbec
 * bez sítě). Přihlašovací údaje uložené v produkční DB jsou šifrované klíčem instance;
 * --credentials-file je zašifruje lokálním klíčem do lokální DB.
 *
 * Použití:
 *   php api/bin/abra-flexi-run.php --supplier=1 --cache=/cesta/k/cache --mode=sync
 *   php api/bin/abra-flexi-run.php --supplier=1 --cache=DIR --mode=initial --years=2025,2026 --offline
 *   php api/bin/abra-flexi-run.php --supplier=1 --credentials-file=~/.config/abra.json --store-credentials
 *   php api/bin/abra-flexi-run.php --supplier=1 --protocol=12      # vypíše uložený protokol běhu
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Http\OutboundUrlGuard;
use MyInvoice\Service\Migration\Abra\AbraConnectionService;
use MyInvoice\Service\Migration\Abra\AbraImportJobService;
use MyInvoice\Service\Migration\Abra\AbraReadOnlyClient;
use MyInvoice\Service\Migration\Abra\AbraRecordingClient;

$options = getopt('', ['supplier:', 'cache:', 'mode:', 'years:', 'offline', 'credentials-file:', 'store-credentials',
    'protocol:', 'user:', 'help']);
if (isset($options['help']) || !isset($options['supplier'])) {
    fwrite(STDERR, "Usage: php api/bin/abra-flexi-run.php --supplier=N [--cache=DIR] [--mode=initial|sync] [--years=Y,Y] [--offline]\n"
        . "       [--credentials-file=FILE --store-credentials] [--protocol=RUN_ID]\n");
    exit(2);
}
$supplierId = (int) $options['supplier'];
/** @var \DI\Container $container */
$container = Bootstrap::buildContainer();
$db = $container->get(Connection::class);
$pdo = $db->pdo();

if (isset($options['protocol'])) {
    $stmt = $pdo->prepare('SELECT protocol FROM abra_flexi_imports WHERE id = ? AND supplier_id = ?');
    $stmt->execute([(int) $options['protocol'], $supplierId]);
    echo json_encode(json_decode((string) $stmt->fetchColumn(), true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if (isset($options['store-credentials'])) {
    $file = (string) ($options['credentials-file'] ?? '');
    $credentials = json_decode((string) @file_get_contents($file), true);
    if (!is_array($credentials) || !isset($credentials['url'], $credentials['username'], $credentials['password'])) {
        fwrite(STDERR, "Soubor s přihlašovacími údaji musí obsahovat JSON {url, username, password}.\n");
        exit(2);
    }
    $encrypted = $container->get(SecretEncryption::class)->encryptFor(
        json_encode(['url' => $credentials['url'], 'username' => $credentials['username'], 'password' => $credentials['password']], JSON_THROW_ON_ERROR),
        'abra-flexi:connection:' . $supplierId,
    );
    $stmt = $pdo->prepare('UPDATE abra_flexi_connections SET credentials_enc = ? WHERE supplier_id = ?');
    $stmt->execute([$encrypted, $supplierId]);
    echo $stmt->rowCount() === 1 ? "Přihlašovací údaje uloženy lokálním klíčem.\n" : "Firma nemá připojení ABRA Flexi.\n";
    exit($stmt->rowCount() === 1 ? 0 : 1);
}

$cache = (string) ($options['cache'] ?? '');
if ($cache === '') {
    fwrite(STDERR, "Chybí --cache=DIR.\n");
    exit(2);
}
$client = new AbraRecordingClient($container->get(OutboundUrlGuard::class), $cache, isset($options['offline']));
$container->set(AbraReadOnlyClient::class, $client);

$status = $container->get(AbraConnectionService::class)->status($supplierId);
$mode = (string) ($options['mode'] ?? ($status['imported'] ? 'sync' : 'initial'));
$params = ['mode' => $mode, 'connection_version' => $status['connection_version']];
if ($mode === 'initial') {
    $years = array_values(array_filter(array_map('intval', explode(',', (string) ($options['years'] ?? '')))));
    if ($years === []) {
        fwrite(STDERR, "Počáteční převod potřebuje --years.\n");
        exit(2);
    }
    $params['years'] = $years;
} else {
    $params['years'] = $status['selected_years'];
}
$userId = (int) ($options['user'] ?? $pdo->query('SELECT MIN(user_id) FROM user_suppliers WHERE supplier_id = ' . $supplierId)->fetchColumn());

$jobs = $container->get(ImportJobRepository::class);
$jobId = $jobs->create($supplierId, AbraImportJobService::SOURCE, $params, $userId);
$started = microtime(true);
fwrite(STDERR, sprintf("Úloha #%d (%s, roky %s)\n", $jobId, $mode, implode(',', $params['years'])));
$container->get(AbraImportJobService::class)->run($jobId);

$job = $jobs->findById($jobId);
$run = $pdo->prepare('SELECT id, status, protocol FROM abra_flexi_imports WHERE job_id = ? AND supplier_id = ?');
$run->execute([$jobId, $supplierId]);
$row = $run->fetch(PDO::FETCH_ASSOC) ?: [];
$stats = $client->stats();
fwrite(STDERR, sprintf("Hotovo za %.1f s: úloha %s, běh #%s %s, cache %d zásahů / %d stažení\n",
    microtime(true) - $started, $job['status'] ?? '?', $row['id'] ?? '-', $row['status'] ?? '-', $stats['hits'], $stats['misses']));
if (($job['last_error'] ?? '') !== '') fwrite(STDERR, 'Chyba: ' . $job['last_error'] . "\n");
echo json_encode(json_decode((string) ($row['protocol'] ?? 'null'), true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
exit(in_array($job['status'] ?? '', ['completed', 'completed_with_warnings'], true) ? 0 : 1);
