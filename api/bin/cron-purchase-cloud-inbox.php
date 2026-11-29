<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Cron\CronRun;
use MyInvoice\Service\License\LicenseConsistency;
use MyInvoice\Service\License\LicenseService;
use MyInvoice\Service\OAuth\OAuthException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxAuthorization;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxClient;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxJournal;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxRemoteException;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSource;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsService;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxSettingsStore;
use MyInvoice\Service\PurchaseInvoice\CloudInbox\CloudInboxWorker;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;

$option = $argv[1] ?? null;
if ($argc > 2 || ($option !== null && !preg_match('/^--(verify|authorize-onedrive)=([a-zA-Z0-9_-]{1,64})$/D', $option, $match))) {
    fwrite(STDERR, "Použití: php api/bin/cron-purchase-cloud-inbox.php [--verify=zdroj|--authorize-onedrive=zdroj]\n");
    exit(2);
}
$mode = $match[1] ?? null;
$only = $match[2] ?? null;

$container = Bootstrap::buildContainer();
$config = $container->get(Config::class);
$pdo = $container->get(Connection::class)->pdo();
$run = $mode === null ? CronRun::start($pdo, 'cron-purchase-cloud-inbox') : null;
try {
    $licensed = $container->get(LicenseService::class)->current()->hasCloudInboxFeatures()
        && $container->get(LicenseConsistency::class)->allowsCommercial();
} catch (Throwable) {
    $run?->finish('error', ['error' => 'license_state_unavailable']);
    fwrite(STDERR, "Stav licence se nepodařilo ověřit.\n");
    exit(1);
}
if (!$licensed) {
    $run?->finish('ok', ['skipped' => 'license_required']);
    if ($mode !== null) fwrite(STDERR, "Import ze sdíleného disku vyžaduje platnou licenci pro podvojné účetnictví.\n");
    exit($mode === null ? 0 : 1);
}

$journal = $container->get(CloudInboxJournal::class);
$worker = $container->get(CloudInboxWorker::class);
$http = new Client();
$authorization = new CloudInboxAuthorization($http, $journal);
$sources = $config->get('purchase_invoice.cloud_inbox.sources', []);

if (!is_array($sources)) {
    $run?->finish('error', ['error' => 'invalid_source_configuration']);
    fwrite(STDERR, "Neplatná konfigurace cloudových zdrojů.\n");
    exit(1);
}
$store = $container->get(CloudInboxSettingsStore::class);
$uiSources = $mode === null ? $store->enabledSources() : [];
if ($mode === null && !$config->get('purchase_invoice.cloud_inbox.enabled', false)) $sources = [];
if ($mode === null && $sources === [] && $uiSources === []) {
    $run?->finish('ok', ['skipped' => 'no_cloud_sources']);
    exit(0);
}
if ($only !== null) {
    if (!array_key_exists($only, $sources)) {
        fwrite(STDERR, "Cloudový zdroj neexistuje.\n");
        exit(1);
    }
    $sources = [$only => $sources[$only]];
}

$reports = [];
$seen = [];
$failed = false;
$worked = false;
$supplierExists = $pdo->prepare('SELECT 1 FROM supplier WHERE id = ?');
foreach ($sources as $label => $settings) {
    $lockedSource = null;
    try {
        if (!is_array($settings)) throw new CloudInboxRemoteException('invalid_source_configuration');
        if (($settings['enabled'] ?? true) === false && $mode === null) continue;
        $source = CloudInboxSource::fromConfig($settings);
        $supplierExists->execute([$source->supplierId]);
        if (!$supplierExists->fetchColumn()) throw new CloudInboxRemoteException('supplier_missing');
        if (!$store->allowsCompany($source->supplierId)) {
            if ($mode !== null) throw new CloudInboxRemoteException('wrong_accounting_mode');
            $reports[$label] = ['skipped' => 'wrong_accounting_mode'];
            continue;
        }
        $token = null;
        if ($source->provider === 'sharepoint' && $source->needsResolution()) {
            $token = $authorization->accessToken($source);
            $source = (new CloudInboxClient($http, $source, $token))->resolveFolderIds();
        }
        if (isset($seen[$source->key])) throw new CloudInboxRemoteException('duplicate_source_configuration');
        $seen[$source->key] = true;

        if ($mode === 'authorize-onedrive') {
            $device = $authorization->startPersonalLogin($source);
            if (!in_array($device->verificationUri, ['https://www.microsoft.com/link', 'https://www.microsoft.com/devicelogin',
                'https://microsoft.com/devicelogin'], true) || !preg_match('/^[a-zA-Z0-9-]{4,32}$/D', $device->userCode)) {
                throw new CloudInboxRemoteException('invalid_device_login_url');
            }
            printf("Na adrese %s zadejte kód %s a přihlaste se k osobnímu OneDrivu.\n", $device->verificationUri, $device->userCode);
            $deadline = time() + $device->expiresIn;
            $interval = $device->interval;
            $tokens = null;
            while (time() + $interval < $deadline) {
                sleep($interval);
                try {
                    $tokens = $authorization->pollPersonalLogin($source, $device->deviceCode);
                    break;
                } catch (OAuthException $e) {
                    if ($e->errorCode === OAuthException::SLOW_DOWN) $interval += 5;
                    elseif ($e->errorCode !== OAuthException::AUTHORIZATION_PENDING) throw $e;
                }
            }
            if ($tokens?->refreshToken === null) throw new CloudInboxRemoteException('onedrive_login_incomplete');
            $resolved = (new CloudInboxClient($http, $source, $tokens->accessToken))->resolveFolderIds();
            (new CloudInboxClient($http, $resolved, $tokens->accessToken))->verifyFolders();
            if (!$journal->lock($source)) throw new CloudInboxRemoteException('source_busy');
            $lockedSource = $source;
            $journal->storeRefreshToken($source, $tokens->refreshToken);
            echo "Osobní OneDrive byl připojen.\n";
            continue;
        }

        if (!$journal->lock($source)) {
            if ($mode !== null) throw new CloudInboxRemoteException('source_busy');
            $reports[$label] = ['skipped' => 'source_busy'];
            continue;
        }
        $lockedSource = $source;
        $token ??= $authorization->accessToken($source);
        $client = new CloudInboxClient($http, $source, $token);
        if ($source->needsResolution()) {
            $source = $client->resolveFolderIds();
            $client = new CloudInboxClient($http, $source, $token);
        }
        if ($mode === 'verify') {
            $client->verifyFolders();
            echo "Složky jsou dostupné.\n";
            echo json_encode(['drive_id' => $source->driveId, 'folder_id' => $source->folderId, 'archive_id' => $source->archiveId]) . "\n";
            continue;
        }
        $result = $worker->run($source, $client);
        $reports[$label] = $result;
        $failed = $failed || $result['errors'] !== [];
        $worked = $worked || $result['received'] + $result['duplicates'] + $result['archived'] + $result['rejected'] + $result['changed'] > 0;
    } catch (\Throwable $e) {
        $failed = true;
        $code = match (true) {
            $e instanceof CloudInboxRemoteException, $e instanceof OAuthException,
            $e instanceof PurchaseInvoiceSubmissionException => $e->errorCode,
            $e instanceof \InvalidArgumentException => 'invalid_source_configuration',
            default => 'cloud_inbox_internal_error',
        };
        $reports[$label] = ['error' => $code];
    } finally {
        if ($lockedSource !== null) $journal->unlock($lockedSource);
    }
}

if ($uiSources !== []) {
    $settings = $container->get(CloudInboxSettingsService::class);
    foreach ($uiSources as $connection) {
        $supplierId = (int) $connection['supplier_id'];
        $provider = $connection['provider'];
        $label = "app:{$supplierId}:{$provider}";
        try {
            $result = $settings->run($supplierId, $worker, $provider);
            $reports[$label] = $result;
            $failed = $failed || ($result['errors'] ?? []) !== [];
            $worked = $worked || array_sum(array_intersect_key($result,
                array_fill_keys(['received', 'duplicates', 'archived', 'rejected', 'changed'], true))) > 0;
        } catch (\Throwable $error) {
            if ($error instanceof OAuthException && $error->errorCode === OAuthException::CONNECTION_BUSY) {
                $reports[$label] = ['skipped' => 'source_busy'];
                continue;
            }
            $failed = true;
            $reports[$label] = ['error' => match (true) {
                $error instanceof CloudInboxRemoteException, $error instanceof OAuthException,
                $error instanceof PurchaseInvoiceSubmissionException => $error->errorCode,
                default => 'cloud_inbox_internal_error',
            }];
        }
    }
}

echo json_encode($reports, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n";
$run?->finish($failed ? 'error' : 'ok', ['sources' => $reports], didWork: $worked || $failed);
exit($failed ? 1 : 0);
